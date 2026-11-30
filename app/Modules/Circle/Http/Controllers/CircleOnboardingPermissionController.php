<?php

namespace App\Modules\Circle\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Circle\Services\CircleAccessPolicy;
use App\Modules\Circle\Services\CircleConsentPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Only the current member can change their own reviewed permission.
 * The existing M10 and M11 APIs continue to own location and Ping.
 */
final class CircleOnboardingPermissionController extends Controller
{
    public function __construct(private readonly CircleAccessPolicy $access,
        private readonly CircleConsentPolicy $consent) {}

    private function actor(Request $request,string $circle): string
    {
        $user=(string)$request->attributes->get('orbit_session')->user_id;
        abort_unless($this->access->isMember($circle,$user)&&
            DB::table('circle_members')->where('circle_id',$circle)->where('user_id',$user)
                ->whereNull('removed_at')->where('role','!=','restricted')->exists(),404,'Circle unavailable.');
        return $user;
    }

    private function privacy(string $user): array
    {
        $value=DB::table('orbit_user_preferences')->where('user_id',$user)->value('privacy');
        return is_string($value)?(json_decode($value,true)?:[]):[];
    }

    private function record(string $circle,string $user,string $key): ?object
    {
        return DB::table('circle_permissions')->where('circle_id',$circle)
            ->where('scope_key','user:'.$user)->where('subject_user_id',$user)
            ->where('permission_key',$key)->first();
    }

    private function response(string $circle,string $user): JsonResponse
    {
        $momentsAvailable=config('orbit_moments.enabled')===true&&config('orbit_circle.consumer_enabled.moments')===true;
        $moment=$this->record($circle,$user,'moments');
        $sos=$this->record($circle,$user,'sos_push');
        return response()->json(['data'=>[
            'moments_available'=>$momentsAvailable,
            'moments_enabled'=>$momentsAvailable&&($this->privacy($user)['moment_default_audience']??'Nobody')==='My Circle'
                &&$moment!==null&&$this->consent->consentCurrentlyValid($moment,'moments'),
            'sos_available'=>config('orbit_sos.enabled')===true,
            'sos_enabled'=>config('orbit_sos.enabled')===true&&($sos===null||(bool)$sos->enabled),
            'emoji_gifting_available'=>false,
        ]])->header('Cache-Control','private, no-store');
    }

    public function show(Request $request,string $circle): JsonResponse
    {
        return $this->response($circle,$this->actor($request,$circle));
    }

    public function update(Request $request,string $circle): JsonResponse
    {
        $user=$this->actor($request,$circle);
        $data=$request->validate(['permission'=>['required',Rule::in(['moments','sos_push'])],
            'enabled'=>['required','boolean'],'confirm'=>['required','accepted']]);
        DB::transaction(function()use($request,$circle,$user,$data){
            DB::table('orbit_users')->where('id',$user)->lockForUpdate()->first();
            $this->actor($request,$circle);
            $key=$data['permission'];$enabled=(bool)$data['enabled'];
            if($key==='moments'&&$enabled){
                abort_unless(config('orbit_moments.enabled')===true&&config('orbit_circle.consumer_enabled.moments')===true,
                    503,'Circle Moment sharing is not enabled.');
                abort_unless(($this->privacy($user)['moment_default_audience']??'Nobody')==='My Circle',
                    422,'Allow My Circle Moments in Privacy Settings first.');
            }
            if($key==='sos_push')abort_unless(config('orbit_sos.enabled')===true,503,'SOS alerts are unavailable.');
            DB::table('circle_permissions')->updateOrInsert([
                'circle_id'=>$circle,'scope_key'=>'user:'.$user,'permission_key'=>$key,
            ],['subject_user_id'=>$user,'enabled'=>$enabled,'expires_at'=>null,
                'value_json'=>$enabled?json_encode(['reviewed'=>true,'audience'=>'circle','duration'=>'persistent']):null,
                'created_at'=>now(),'updated_at'=>now()]);
            DB::table('circles')->where('id',$circle)->increment('revision',1,['updated_at'=>now()]);
        },3);
        return $this->response($circle,$user);
    }
}
