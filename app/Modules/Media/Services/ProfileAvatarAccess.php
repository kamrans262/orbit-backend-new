<?php

namespace App\Modules\Media\Services;

use App\Models\OrbitUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Modules\Social\Services\SocialGraphService;

/** Current, device-authorized profile photos only. No plaintext or public URL. */
final class ProfileAvatarAccess
{
    public function reference(string $subject,string $viewer,string $device): ?string
    {
        $photos=app(\App\Modules\Profile\Services\ProfilePhotoService::class);
        if($photos->ownReference($subject)!==null)return $photos->reference($subject,$viewer);
        if(config('orbit_media.enabled')!==true)return null;
        $id=OrbitUser::query()->whereKey($subject)->where('status','active')
            ->whereNull('deletion_requested_at')->value('avatar_media_id');
        if(!$id)return null;
        $m=DB::table('media_objects')->where('id',$id)->where('owner_user_id',$subject)
            ->where('purpose','avatar')->where('kind','image')->first();
        if(!$m || !app(MediaPolicy::class)->canRead($m,$viewer))return null;
        $allowed=DB::table('media_device_key_envelopes as e')
            ->join('media_audience_grants as g','g.id','=','e.grant_id')
            ->join('devices as d','d.id','=','e.recipient_device_id')
            ->where('e.media_id',$id)->where('g.media_id',$id)
            ->where('g.recipient_user_id',$viewer)->where('d.user_id',$viewer)
            ->where('e.recipient_device_id',$device)->where('d.trust_state','trusted')
            ->whereNotNull('d.approved_at')->whereNull('d.revoked_at')
            ->where('e.variant','original')->whereNull('e.revoked_at')->whereNull('g.revoked_at')
            ->where(fn($q)=>$q->whereNull('g.expires_at')->orWhere('g.expires_at','>',now()))->exists();
        return $allowed?(string)$id:null;
    }

    /** Only the owner can request missing key envelopes for the current photo.
     * Existing location-specific grants remain distinct from social grants. */
    public function missing(string $media,string $owner,string $device,bool $forUpload=false): array
    {
        if($forUpload){
            // Before profile publication, permit only a newly uploaded, owner-owned
            // avatar with an active owner envelope on the authenticated device.
            $m=DB::table('media_objects')->where('id',$media)->where('owner_user_id',$owner)
                ->where('purpose','avatar')->where('kind','image')->where('created_at','>=',now()->subHour())->first();
            abort_unless($m && app(MediaPolicy::class)->canRead($m,$owner),404,'Avatar unavailable.');
            $authorized=DB::table('media_device_key_envelopes as e')->join('media_audience_grants as g','g.id','=','e.grant_id')
                ->join('devices as d','d.id','=','e.recipient_device_id')
                ->where('e.media_id',$media)->where('g.media_id',$media)->where('g.issuer_user_id',$owner)
                ->where('g.recipient_user_id',$owner)->where('g.audience_kind','only_me')
                ->where('d.id',$device)->where('d.user_id',$owner)->where('d.trust_state','trusted')
                ->whereNotNull('d.approved_at')->whereNull('d.revoked_at')
                ->where('e.variant','original')->whereNull('e.revoked_at')->whereNull('g.revoked_at')
                ->where(fn($q)=>$q->whereNull('g.expires_at')->orWhere('g.expires_at','>',now()))->exists();
            abort_unless($authorized,404,'Avatar unavailable.');
        }else{
            // Distinguish recovery of the current owner's own photo from
            // a missing/foreign media object. Never grant access without an envelope.
            $current=OrbitUser::query()->whereKey($owner)->where('status','active')
                ->whereNull('deletion_requested_at')->value('avatar_media_id');
            abort_unless($current===$media,404,'Current avatar unavailable.');
            $object=DB::table('media_objects')->where('id',$media)->where('owner_user_id',$owner)
                ->where('purpose','avatar')->where('kind','image')->first();
            abort_unless($object&&app(MediaPolicy::class)->canRead($object,$owner),404,'Current avatar unavailable.');
            abort_unless($this->reference($owner,$owner,$device)===$media,404,'Current device has no avatar key.');
        }
        $friends=DB::table('friendships')->where(fn($q)=>$q->where('user_low_id',$owner)->orWhere('user_high_id',$owner))->get();
        $eligible=[$owner];
        $policy=app(MediaPolicy::class);
        foreach($friends as $friend){
            $other=$friend->user_low_id===$owner?$friend->user_high_id:$friend->user_low_id;
            if($policy->recipientEligible($owner,$other,'selected_friends',null))$eligible[]=$other;
        }
        // The location-avatar extension is optional on staged deployments.
        // Do not reference its column before the migration is applied.
        $hasLocationAvatar=Schema::hasTable('location_shares') && Schema::hasColumn('location_shares','avatar_grant_id');
        $devices=DB::table('devices')->whereIn('user_id',$eligible)
            ->where('trust_state','trusted')->whereNotNull('approved_at')
            ->whereNull('revoked_at')->whereNotNull('public_key')
            ->whereNotExists(function($q)use($media,$owner,$hasLocationAvatar){
                $q->selectRaw('1')->from('media_device_key_envelopes as e')
                    ->join('media_audience_grants as g','g.id','=','e.grant_id')
                    ->whereColumn('e.recipient_device_id','devices.id')
                    ->whereColumn('g.recipient_user_id','devices.user_id')
                    ->where('e.media_id',$media)->where('g.media_id',$media)
                    ->where('g.issuer_user_id',$owner)->where('e.variant','original')
                    ->whereNull('e.revoked_at')->whereNull('g.revoked_at')->whereNull('g.expires_at')
                    ->whereIn('g.audience_kind',['only_me','selected_friends','accepted_friends'])
                    ->when($hasLocationAvatar,fn($grants)=>$grants->whereNotExists(fn($l)=>$l->selectRaw('1')->from('location_shares as s')
                        ->whereColumn('s.avatar_grant_id','g.id')));
            })->orderBy('id')->limit(101)->get(['id','user_id','public_key']);
        $more=$devices->count()>100;
        $rows=[];
        foreach($devices->take(100) as $d){
            $decoded=base64_decode((string)$d->public_key,true);
            if($decoded===false||strlen($decoded)!==32)continue;
            $rows[]=['user_id'=>$d->user_id,'device_id'=>$d->id,'public_key'=>$d->public_key];
        }
        return ['devices'=>$rows,'has_more'=>$more];
    }

    /** Explicitly revoke social avatar grants in either direction on block/unfriend. */
    public function revokePair(string $a,string $b): void
    {
        $ids=DB::table('media_audience_grants as g')
            ->join('media_objects as m','m.id','=','g.media_id')
            ->where('m.purpose','avatar')->whereNull('g.revoked_at')
            ->whereIn('g.audience_kind',['selected_friends','accepted_friends'])
            ->where(fn($q)=>$q->where(fn($x)=>$x->where('g.issuer_user_id',$a)->where('g.recipient_user_id',$b))
                ->orWhere(fn($x)=>$x->where('g.issuer_user_id',$b)->where('g.recipient_user_id',$a)))
            ->pluck('g.id');
        if($ids->isEmpty())return;
        DB::table('media_device_key_envelopes')->whereIn('grant_id',$ids)->update(['revoked_at'=>now(),'updated_at'=>now()]);
        DB::table('media_audience_grants')->whereIn('id',$ids)->update(['revoked_at'=>now(),'updated_at'=>now()]);
    }
}
