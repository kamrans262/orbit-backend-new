<?php
namespace App\Modules\Moments\Services;

use App\Modules\Social\Services\SocialGraphService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Only explicitly published Everyone content uses server-held keys.
 * Private device envelopes and other media purposes are never eligible.
 */
final class PublicMomentKeys
{
    public function store(string $moment,object $media,array $keys):void
    {
        $variant=match($media->kind){'image'=>'thumbnail','video'=>'poster','audio'=>'waveform',default=>abort(422)};
        abort_unless(count($keys)===2,422,'Original and preview keys required.');
        $seen=[];
        foreach($keys as $key){
            abort_unless(is_array($key)&&in_array($key['variant']??null,['original',$variant],true)
                && !isset($seen[$key['variant']])&&($key['owner']??null)===$media->owner_user_id
                &&($key['purpose']??null)==='moment'&&is_string($key['transfer']??null)
                &&strlen($key['transfer'])<=100&&strlen($key['transfer'])>0
                &&is_int($key['length']??null)&&$key['length']>0&&$key['length']<=262144000
                &&is_string($key['key']??null)&&strlen(base64_decode($key['key'],true)?:'')===32
                &&is_string($key['prefix']??null)&&strlen(base64_decode($key['prefix'],true)?:'')===8,422,'Invalid public media manifest.');
            $v=$key['variant'];$seen[$v]=true;
            $bytes=$v==='original'?$media->cipher_bytes:DB::table('media_variants')->where('media_id',$media->id)->where('variant',$v)->where('state','ready')->value('cipher_bytes');
            abort_unless((int)$bytes===$key['length']+16*(int)ceil($key['length']/8388592),422,'Public media size mismatch.');
            $material=array_intersect_key($key,array_flip(['owner','transfer','purpose','variant','length','key','prefix']));
            DB::table('public_moment_keys')->insert(['moment_id'=>$moment,'variant'=>$v,'material'=>Crypt::encryptString(json_encode($material,JSON_THROW_ON_ERROR))]);
        }
    }

    public static function enabled(): bool
    {
        return config('orbit_moments.public_enabled')===true
            && (bool)config('orbit_moments.public_allow',true)
            && config('orbit_moments.enabled')===true
            && config('orbit_media.enabled')===true;
    }

    public function record(string $media,string $viewer,string $variant='original'):?object
    {
        if(!self::enabled())return null;
        $row=DB::table('public_moment_keys as k')->join('moments as m','m.id','=','k.moment_id')
            ->join('moment_media as mm','mm.moment_id','=','m.id')->join('media_objects as o','o.id','=','mm.media_id')
            ->where('mm.media_id',$media)->where('mm.role','primary')->where('k.variant',$variant)
            ->where('m.audience_kind','everyone')->where('m.state','published')->whereNull('m.deleted_at')->where('m.view_expires_at','>',now())
            ->where('o.purpose','moment')->where('o.state','ready')->whereNull('o.deleted_at')
            ->where(fn($q)=>$q->whereNull('o.retention_deadline')->orWhere('o.retention_deadline','>',now()))
            ->whereColumn('o.owner_user_id','m.creator_id')
            ->whereExists(fn($q)=>$q->selectRaw('1')->from('moment_audience as a')->whereColumn('a.moment_id','m.id')->whereColumn('a.version','m.audience_revision')->where('a.context_id','everyone')->whereNull('a.revoked_at'))
            ->first(['m.creator_id','k.material']);
        if(!$row)return null;
        $users=DB::table('orbit_users')->whereIn('id',array_unique([$viewer,$row->creator_id]))->where('status','active')->whereNull('deletion_requested_at')->count();
        if($users!==($viewer===$row->creator_id?1:2)||($viewer!==$row->creator_id&&app(SocialGraphService::class)->isBlockedEitherWay($viewer,$row->creator_id)))return null;
        return $row;
    }

    public function material(object $row):array
    {
        return json_decode(Crypt::decryptString($row->material),true,512,JSON_THROW_ON_ERROR);
    }
}
