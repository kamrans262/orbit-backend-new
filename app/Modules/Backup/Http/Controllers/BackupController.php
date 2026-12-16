<?php
namespace App\Modules\Backup\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Media\Services\MediaPolicy;
use App\Modules\Moments\Services\MomentPolicy;
use App\Modules\Messaging\Services\MessagingAccessPolicy;
use App\Modules\Messaging\Services\MessagingReleaseGate;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class BackupController extends Controller
{
    public function __construct(private readonly MediaPolicy $media,
        private readonly MomentPolicy $moments,private readonly MessagingAccessPolicy $messages){}
    private function session(Request $r):object{
        abort_unless(config('orbit_backup.enabled')===true &&
            \Illuminate\Support\Facades\Schema::hasTable('orbit_backup_challenges'),503,'Backup is unavailable.');
        $s=$r->attributes->get('orbit_session');abort_unless($s,401);
        $this->messages->assertSession((string)$s->user_id,(string)$s->device_id);
        abort_unless(DB::table('devices')->where('id',$s->device_id)->where('user_id',$s->user_id)
            ->whereNotNull('approved_at')->exists(),403,'Approved device required.');
        return $s;
    }
    private function response(array $data):JsonResponse{
        return response()->json(['data'=>$data])->header('Cache-Control','private, no-store');
    }
    private function hash(string $value):string{
        return hash_hmac('sha256','orbit-backup-v1|'.$value,(string)config('app.key'));
    }
    private function source(string $owner,string $source):void{
        abort_unless(DB::table('devices')->where('id',$source)->where('user_id',$owner)->exists(),
            404,'Backup source unavailable.');
    }
    public function requestCode(Request $r):JsonResponse{
        $s=$this->session($r);
        $d=$r->validate(['backup_id'=>'required|uuid','source_device_id'=>'required|uuid',
            'email'=>'sometimes|required|email|max:190']);
        $this->source($s->user_id,$d['source_device_id']);
        // Auto-select the oldest verified registered email; legacy clients
        // may still specify an address belonging to the same account.
        $addresses=DB::table('user_identities')->where('user_id',$s->user_id)
            ->where('provider','email')->whereNotNull('verified_at')->whereNotNull('email_norm');
        if(isset($d['email']))$addresses->where('email_norm',strtolower(trim($d['email'])));
        $email=$addresses->orderBy('created_at')->orderBy('id')->value('email_norm');
        abort_unless(is_string($email)&&filter_var($email,FILTER_VALIDATE_EMAIL),
            422,'A verified registered email is required to restore.');
        [$local,$domain]=explode('@',$email,2);
        $masked=substr($local,0,1).'***@'.$domain;
        $key='orbit:backup:request:'.$this->hash($s->user_id);
        abort_if(RateLimiter::tooManyAttempts($key,3),429,'Try again in a few minutes.');
        RateLimiter::hit($key,600);
        $id=(string)Str::uuid();$code=(string)random_int(100000,999999);
        DB::transaction(function()use($s,$d,$id,$code){
            DB::table('orbit_users')->where('id',$s->user_id)->lockForUpdate()->first();
            DB::table('orbit_backup_challenges')->where('session_id',$s->id)
                ->whereNull('verified_at')->delete();
            DB::table('orbit_backup_challenges')->insert(['id'=>$id,'user_id'=>$s->user_id,
                'session_id'=>$s->id,'device_id'=>$s->device_id,'backup_id'=>$d['backup_id'],
                'source_device_id'=>$d['source_device_id'],'code_hash'=>$this->hash($id.'|'.$code),
                'expires_at'=>now()->addMinutes(5),'created_at'=>now(),'updated_at'=>now()]);
        });
        try{
            Mail::raw('Your Orbit backup restore code is '.$code.'. It expires in 5 minutes. Never share it.',
                fn($m)=>$m->to($email)->subject('Orbit backup restore verification'));
        }catch(\Throwable){
            DB::table('orbit_backup_challenges')->where('id',$id)->delete();
            abort(503,'Recovery email could not be delivered.');
        }
        return $this->response(['challenge_id'=>$id,'masked_email'=>$masked]);
    }
    public function verifyCode(Request $r):JsonResponse{
        $s=$this->session($r);$d=$r->validate(['challenge_id'=>'required|uuid','code'=>'required|digits:6']);
        $ticket=DB::transaction(function()use($s,$d){
            $row=DB::table('orbit_backup_challenges')->where('id',$d['challenge_id'])
                ->where('session_id',$s->id)->where('user_id',$s->user_id)->where('device_id',$s->device_id)
                ->lockForUpdate()->first();
            if(!$row||$row->verified_at||$row->attempts>=5||now()->gte($row->expires_at))return null;
            DB::table('orbit_backup_challenges')->where('id',$row->id)->increment('attempts');
            if(!hash_equals($row->code_hash,$this->hash($row->id.'|'.$d['code'])))return null;
            $token=bin2hex(random_bytes(32));
            DB::table('orbit_backup_challenges')->where('id',$row->id)->update([
                'verified_at'=>now(),'ticket_hash'=>$this->hash($token),'restore_expires_at'=>now()->addMinutes(20),
                'updated_at'=>now()]);
            return $token;
        });
        abort_unless($ticket,422,'Invalid or expired backup code.');
        return $this->response(['restore_ticket'=>$ticket]);
    }
    private function ticket(Request $r,object $s):object{
        $d=$r->validate(['restore_ticket'=>'required|string|size:64','backup_id'=>'required|uuid']);
        $row=DB::table('orbit_backup_challenges')->where('session_id',$s->id)
            ->where('user_id',$s->user_id)->where('device_id',$s->device_id)
            ->where('backup_id',$d['backup_id'])->where('ticket_hash',$this->hash($d['restore_ticket']))
            ->whereNotNull('verified_at')->where('restore_expires_at','>',now())->first();
        abort_unless($row,403,'Verify a fresh backup OTP.');
        $this->source($s->user_id,$row->source_device_id);
        return $row;
    }
    /** A source envelope must still be within the current live grant. No revoked
     * grants, expired Moments, unrelated accounts, or private chat attachments. */
    private function allowedMedia(object $e,string $owner):bool{
        if($e->recipient_user_id!==$owner||$e->grant_revoked!==null||$e->envelope_revoked!==null||
            ($e->grant_expires!==null&&now()->gte($e->grant_expires)))return false;
        $m=DB::table('media_objects')->where('id',$e->media_id)->first();
        if(!$m||!$this->media->canRead($m,$owner)||$e->issuer_user_id!==$m->owner_user_id)return false;
        if($m->purpose==='avatar')return $e->variant==='original'&&$m->owner_user_id===$owner
            &&$e->audience_kind==='only_me'&&DB::table('orbit_users')->where('id',$owner)->value('avatar_media_id')===$m->id;
        if($m->purpose!=='moment')return false;
        $moment=DB::table('moment_media as mm')->join('moments as m','m.id','=','mm.moment_id')
            ->where('mm.media_id',$m->id)->where('mm.role','primary')->first(['m.*']);
        if(!$moment||!$this->moments->active($moment))return false;
        if($m->owner_user_id===$owner)return $e->audience_kind==='only_me';
        $contexts=DB::table('moment_recipients')->where('moment_id',$moment->id)
            ->where('viewer_id',$owner)->where('authorizing_grant_id',$e->grant_id)
            ->where('version',$moment->audience_revision)->whereNull('revoked_at')->pluck('context_id');
        foreach($contexts as $context)if($this->moments->context($moment,$owner,$context)===$context)return true;
        return false;
    }
    private function mediaQuery(string $source){
        return DB::table('media_device_key_envelopes as e')
            ->join('media_audience_grants as g','g.id','=','e.grant_id')
            ->join('media_objects as m','m.id','=','e.media_id')
            ->where('e.recipient_device_id',$source)->whereColumn('g.media_id','e.media_id')
            ->whereIn('m.purpose',['avatar','moment'])->whereNull('e.revoked_at')->whereNull('g.revoked_at')
            ->where(fn($q)=>$q->whereNull('g.expires_at')->orWhere('g.expires_at','>',now()))
            ->select(['e.*','e.revoked_at as envelope_revoked','g.revoked_at as grant_revoked',
                'g.expires_at as grant_expires','g.recipient_user_id','g.issuer_user_id','g.audience_kind']);
    }
    public function mediaKeys(Request $r):JsonResponse{
        $s=$this->session($r);
        $d=$r->validate(['after'=>'nullable|uuid']);
        $rows=$this->mediaQuery($s->device_id)->when(isset($d['after']),fn($q)=>$q->where('e.id','>',$d['after']))
            ->orderBy('e.id')->limit(50)->get();
        $items=[];
        foreach($rows as $e)if($this->allowedMedia($e,$s->user_id))$items[]=[
            'envelope_id'=>$e->id,'media_id'=>$e->media_id,'variant'=>$e->variant,
            'wrapped_key_ciphertext'=>$e->wrapped_key_ciphertext];
        return $this->response(['items'=>$items,'next'=>$rows->count()===50?$rows->last()->id:null]);
    }
    public function restoreMedia(Request $r):JsonResponse{
        $s=$this->session($r);$ticket=$this->ticket($r,$s);
        $d=$r->validate(['items'=>'required|array|min:1|max:20',
            'items.*.envelope_id'=>'required|uuid|distinct','items.*.wrap'=>'required|string|max:8192']);
        $count=DB::transaction(function()use($s,$ticket,$d){
            $n=0;
            foreach($d['items'] as $item){
                $e=$this->mediaQuery($ticket->source_device_id)->where('e.id',$item['envelope_id'])->first();
                if(!$e)continue;
                // Same lock ordering as the existing Moment mutation path.
                $ids=array_unique([$s->user_id,$e->issuer_user_id]);sort($ids,SORT_STRING);
                DB::table('orbit_users')->whereIn('id',$ids)->orderBy('id')->lockForUpdate()->get();
                DB::table('media_objects')->where('id',$e->media_id)->lockForUpdate()->first();
                $e=$this->mediaQuery($ticket->source_device_id)->where('e.id',$item['envelope_id'])->first();
                if(!$e||!$this->allowedMedia($e,$s->user_id))continue;
                $this->messages->assertSession($s->user_id,$s->device_id);
                $old=json_decode($e->wrapped_key_ciphertext,true);
                $new=json_decode($item['wrap'],true);
                if(!is_array($old)||!is_array($new))continue;
                if(array_diff(array_keys($new),['v','owner','transfer','purpose','variant','prefix','length','ephemeral','salt','nonce','data','mac']))continue;
                foreach(['v','owner','transfer','purpose','variant','prefix','length'] as $k)
                    if(!array_key_exists($k,$old)||!array_key_exists($k,$new)||$old[$k]!==$new[$k])continue 2;
                foreach(['ephemeral'=>32,'salt'=>24,'nonce'=>12,'data'=>32,'mac'=>16] as $k=>$size){
                    $raw=is_string($new[$k]??null)?base64_decode($new[$k],true):false;
                    if($raw===false||strlen($raw)!==$size)continue 2;
                }
                $slot=['grant_id'=>$e->grant_id,'recipient_device_id'=>$s->device_id,'variant'=>$e->variant];
                // Never overwrite or resurrect a previously revoked envelope.
                $existing=DB::table('media_device_key_envelopes')->where($slot)->first();
                if($existing){if($existing->revoked_at===null)$n++;continue;}
                DB::table('media_device_key_envelopes')->insert($slot+[
                    'id'=>(string)Str::uuid7(),'media_id'=>$e->media_id,'key_version'=>'v1',
                    'algorithm'=>'x25519-hkdfsha256-aes256gcm-v1','wrapped_key_ciphertext'=>$item['wrap'],
                    'created_at'=>now(),'updated_at'=>now()]);
                $n++;
            }
            return $n;
        },3);
        return $this->response(['accepted'=>$count]);
    }
    public function restoreMessages(Request $r):JsonResponse{
        $s=$this->session($r);$ticket=$this->ticket($r,$s);
        abort_unless(MessagingReleaseGate::protocols($s->user_id)!==[],503,'Messaging unavailable.');
        $d=$r->validate(['message_ids'=>'required|array|min:1|max:100','message_ids.*'=>'required|uuid|distinct']);
        $items=DB::transaction(function()use($s,$ticket,$d){
            $out=[];
            foreach($d['message_ids'] as $id){
                $m=DB::table('messaging_messages')->where('id',$id)->where('kind','text')
                    ->whereNull('redacted_at')->where('expires_at','>',now())->lockForUpdate()->first();
                if(!$m)continue;
                $thread=DB::table('messaging_conversations')->where('id',$m->conversation_id)->first();
                if(!$thread)continue;
                try{$this->messages->assertConversation($thread,$s->user_id);}
                catch(HttpExceptionInterface $e){if($e->getStatusCode()===404)continue;throw $e;}
                if($m->sender_id!==$s->user_id&&$thread->kind==='circle'
                    &&!$this->messages->canCirclePair($thread->circle_id,$m->sender_id,$s->user_id))continue;
                if($m->sender_id!==$s->user_id&&$thread->kind==='direct'
                    &&!$this->messages->canDirect($s->user_id,$m->sender_id))continue;
                $source=$ticket->source_device_id;
                $possessed=($m->sender_id===$s->user_id&&$m->sender_device_id===$source)
                    ||DB::table('messaging_envelopes')->where('message_id',$id)->where('recipient_device_id',$source)->exists()
                    ||DB::table('orbit_backup_restored_messages')->where('message_id',$id)->where('recipient_device_id',$source)->exists();
                if(!$possessed)continue;
                // Do not suppress a genuine pending ratchet decrypt on this target.
                if(DB::table('messaging_envelopes')->where('message_id',$id)->where('recipient_device_id',$s->device_id)->exists())continue;
                DB::table('orbit_backup_restored_messages')->insertOrIgnore([
                    'message_id'=>$id,'recipient_device_id'=>$s->device_id,'created_at'=>now()]);
                $out[]=['id'=>$id,'conversation_id'=>$m->conversation_id,'sender_id'=>$m->sender_id,
                    'created_at'=>\Illuminate\Support\Carbon::parse($m->created_at)->toIso8601String()];
            }
            return $out;
        },3);
        return $this->response(['items'=>$items]);
    }
}
