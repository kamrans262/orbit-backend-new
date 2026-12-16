<?php
namespace App\Modules\Moments\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Media\Services\MediaPolicy;
use App\Modules\Moments\Services\MomentPolicy;
use App\Modules\Realtime\Services\RealtimeAudience;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Owner-device-only addition of encrypted envelopes to existing All Friends Moments. */
final class MomentFriendSyncController extends Controller
{
    private function actor(Request $r): string
    {
        abort_unless(config('orbit_moments.enabled')===true && config('orbit_media.enabled')===true,404);
        $s=$r->attributes->get('orbit_session');abort_unless($s,401);
        abort_unless(DB::table('devices')->where('id',$s->device_id)->where('user_id',$s->user_id)
            ->where('trust_state','trusted')->whereNotNull('approved_at')->whereNull('revoked_at')->exists(),403);
        return (string)$s->user_id;
    }

    private function allowed(string $owner): bool
    {
        $raw=DB::table('orbit_user_preferences')->where('user_id',$owner)->value('privacy');
        $prefs=is_string($raw)?json_decode($raw,true):null;
        return is_array($prefs) && ($prefs['moment_default_audience']??null)==='All Friends';
    }

    private function reply(array $data): JsonResponse
    {
        return response()->json(['data'=>$data])->header('Cache-Control','private, no-store');
    }

    private function variants(object $media): array
    {
        return ['original',match($media->kind){
            'image'=>'thumbnail','video'=>'poster','audio'=>'waveform',default=>abort(422,'Unsupported Moment media.')
        }];
    }

    private function devices(string $recipient): array
    {
        return DB::table('devices')->where('user_id',$recipient)
            ->where('trust_state','trusted')->whereNotNull('approved_at')->whereNull('revoked_at')
            ->whereNotNull('public_key')->get(['id','public_key'])->filter(function($d){
                $key=base64_decode((string)$d->public_key,true);
                return $key!==false && strlen($key)===32;
            })->pluck('id')->all();
    }

    private function currentRecipient(object $m,string $recipient): bool
    {
        return DB::table('moment_recipients as mr')
            ->join('media_audience_grants as g','g.id','=','mr.authorizing_grant_id')
            ->where('mr.moment_id',$m->id)->where('mr.viewer_id',$recipient)
            ->where('mr.context_id','friends')->where('mr.version',$m->audience_revision)
            ->whereNull('mr.revoked_at')->whereNull('g.revoked_at')
            ->where(fn($q)=>$q->whereNull('g.expires_at')->orWhere('g.expires_at','>',now()))
            ->exists();
    }

    public function pending(Request $r,MediaPolicy $mediaPolicy): JsonResponse
    {
        $owner=$this->actor($r);
        if(!$this->allowed($owner))return $this->reply(['items'=>[]]);
        $friends=DB::table('friendships')->where('user_low_id',$owner)->orWhere('user_high_id',$owner)
            ->get(['user_low_id','user_high_id'])->map(fn($f)=>$f->user_low_id===$owner?$f->user_high_id:$f->user_low_id);
        $items=[];
        $moments=DB::table('moments')->where('creator_id',$owner)->where('audience_kind','accepted_friends')
            ->where('state','published')->whereNull('deleted_at')->where('view_expires_at','>',now())
            ->orderByDesc('published_at')->orderByDesc('id')->get(['id','audience_revision']);
        foreach($moments as $m){
            $count=DB::table('moment_recipients')->where('moment_id',$m->id)
                ->where('version',$m->audience_revision)->whereNull('revoked_at')->count();
            $room=max(0,(int)config('orbit_moments.max_recipients',100)-$count);
            if(!$room)continue;
            foreach($friends as $friend){
                if($this->currentRecipient($m,$friend) ||
                    !$mediaPolicy->recipientEligible($owner,$friend,'accepted_friends',null) ||
                    !$this->devices($friend))continue;
                $items[]=['moment_id'=>$m->id,'recipient_id'=>$friend,'revision'=>(int)$m->audience_revision];
                if(count($items)>=10)return $this->reply(['items'=>$items]);
                if(--$room<=0)break;
            }
        }
        return $this->reply(['items'=>$items]);
    }

    public function add(Request $r,string $moment,MediaPolicy $mediaPolicy,MomentPolicy $momentPolicy): JsonResponse
    {
        $owner=$this->actor($r);
        $d=$r->validate([
            'recipient_id'=>['required','uuid'],'revision'=>['required','integer','min:1'],
            'key_envelopes'=>['required','array','min:2','max:300'],
            'key_envelopes.*.device_id'=>['required','uuid'],
            'key_envelopes.*.variant'=>['required','in:original,thumbnail,poster,waveform'],
            'key_envelopes.*.key_version'=>['required','in:v1'],
            'key_envelopes.*.algorithm'=>['required','in:x25519-hkdfsha256-aes256gcm-v1'],
            'key_envelopes.*.wrapped_key_ciphertext'=>['required','string','min:32','max:8192'],
        ]);
        $recipient=$d['recipient_id'];
        $added=DB::transaction(function()use($owner,$recipient,$moment,$d,$mediaPolicy,$momentPolicy):bool{
            // Social mutations lock these same user rows. Use canonical ordering.
            $ids=[$owner,$recipient];sort($ids,SORT_STRING);
            $users=DB::table('orbit_users')->whereIn('id',$ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($users->count()===2 && $users->every(fn($u)=>$u->status==='active' && $u->deletion_requested_at===null),404);
            $m=DB::table('moments')->where('id',$moment)->where('creator_id',$owner)->lockForUpdate()->first();
            abort_unless($m && $momentPolicy->active($m) && $m->audience_kind==='accepted_friends',404,'Moment unavailable.');
            abort_unless($this->allowed($owner) && $mediaPolicy->recipientEligible($owner,$recipient,'accepted_friends',null),403,'Friend audience unavailable.');
            abort_unless((int)$m->audience_revision===(int)$d['revision'],409,'Audience changed.');
            if($this->currentRecipient($m,$recipient))return false;
            $count=DB::table('moment_recipients')->where('moment_id',$moment)
                ->where('version',$m->audience_revision)->whereNull('revoked_at')->count();
            abort_if($count>=(int)config('orbit_moments.max_recipients',100),409,'Audience limit reached.');
            $mediaId=DB::table('moment_media')->where('moment_id',$moment)->where('role','primary')->value('media_id');
            $media=DB::table('media_objects')->where('id',$mediaId)->where('owner_user_id',$owner)
                ->where('purpose','moment')->where('state','ready')->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($media,404,'Media unavailable.');
            $variants=$this->variants($media);
            $devices=$this->devices($recipient);
            abort_unless($devices,409,'Recipient has no trusted device.');
            $expected=[];foreach($devices as $device)foreach($variants as $variant)$expected[]=$device.'|'.$variant;
            $actual=array_map(fn($e)=>$e['device_id'].'|'.$e['variant'],$d['key_envelopes']);
            sort($expected);sort($actual);
            abort_unless($expected===$actual,409,'Recipient device keys changed.');
            $grant=(string)Str::uuid7();$version=(int)$media->policy_version+1;
            DB::table('media_audience_grants')->insert([
                'id'=>$grant,'media_id'=>$mediaId,'issuer_user_id'=>$owner,'recipient_user_id'=>$recipient,
                'circle_id'=>null,'audience_kind'=>'accepted_friends','policy_version'=>$version,
                'expires_at'=>$m->view_expires_at,'created_at'=>now(),'updated_at'=>now(),
            ]);
            foreach($d['key_envelopes'] as $e)DB::table('media_device_key_envelopes')->insert([
                'id'=>(string)Str::uuid7(),'media_id'=>$mediaId,'grant_id'=>$grant,
                'recipient_device_id'=>$e['device_id'],'variant'=>$e['variant'],'key_version'=>$e['key_version'],
                'algorithm'=>$e['algorithm'],'wrapped_key_ciphertext'=>$e['wrapped_key_ciphertext'],
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            $where=['moment_id'=>$moment,'viewer_id'=>$recipient,'context_id'=>'friends'];
            $old=DB::table('moment_recipients')->where($where)->first();
            if($old){
                DB::table('media_audience_grants')->where('id',$old->authorizing_grant_id)->whereNull('revoked_at')
                    ->update(['revoked_at'=>now(),'updated_at'=>now()]);
                DB::table('media_device_key_envelopes')->where('grant_id',$old->authorizing_grant_id)->whereNull('revoked_at')
                    ->update(['revoked_at'=>now(),'updated_at'=>now()]);
                DB::table('moment_recipients')->where($where)->update([
                    'authorizing_grant_id'=>$grant,'version'=>$m->audience_revision,'revoked_at'=>null]);
            }else DB::table('moment_recipients')->insert($where+[
                'id'=>(string)Str::uuid7(),'authorizing_grant_id'=>$grant,'version'=>$m->audience_revision,'created_at'=>now()]);
            DB::table('media_objects')->where('id',$mediaId)->update(['policy_version'=>$version,'updated_at'=>now()]);
            DB::table('moments')->where('id',$moment)->update(['updated_at'=>now()]);
            // Existing recipients keep their revision and keys. No publication/expiry change.
            return true;
        },3);
        // Signal after commit; periodic HTTPS refresh remains available without Firebase.
        if($added)app(RealtimeAudience::class)->moment($moment);
        return $this->reply(['recipient_keys_confirmed'=>true,'added'=>$added]);
    }
}
