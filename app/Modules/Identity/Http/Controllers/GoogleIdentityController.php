<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Models\OrbitDevice;
use App\Models\OrbitUser;
use App\Models\UserIdentity;
use App\Modules\Identity\Services\FirebaseGoogleIdentity;
use App\Modules\Identity\Services\TokenService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class GoogleIdentityController extends Controller
{
    public function login(Request $request,FirebaseGoogleIdentity $firebase,TokenService $tokens): JsonResponse
    {
        $data=$request->validate([
            'id_token'=>['required','string','max:12000'],
            'token_type'=>['sometimes','required',Rule::in(['firebase','google'])],
            'device_public_id'=>['required','uuid'],
            'platform'=>['required',Rule::in(['android','ios'])],
            'device_name'=>['required','string','min:1','max:80'],
        ]);
        $serverExchange=($data['token_type']??'firebase')==='google';
        if ($serverExchange&&$data['platform']!=='android')
            throw new HttpException(422,'Google server exchange is available for Android only.');
        $google=$serverExchange?$firebase->verifyAndroidGoogle($data['id_token']):$firebase->verify($data['id_token']);
        try {
            $result=DB::transaction(function() use($google,$data,$tokens,$request) {
                $identity=UserIdentity::where('provider','google')->where('provider_subject',$google['subject'])->first();
                if ($identity) {
                    $user=OrbitUser::whereKey($identity->user_id)->lockForUpdate()->firstOrFail();
                } else {
                    // Only Google-authoritative Gmail addresses with an
                    // independently verified Orbit email identity can auto-link.
                    // External email addresses still require a trusted session.
                    $emailIdentity=UserIdentity::where('provider','email')
                        ->where('provider_subject',$google['email'])->whereNotNull('verified_at')->first();
                    if ($emailIdentity && str_ends_with($google['email'],'@gmail.com')) {
                        $user=OrbitUser::whereKey($emailIdentity->user_id)->lockForUpdate()->firstOrFail();
                        if ($user->status!=='active') throw new HttpException(403,'This Orbit account is unavailable.');
                        $existing=UserIdentity::where('provider','google')->where('user_id',$user->id)->lockForUpdate()->first();
                        if ($existing && $existing->provider_subject!==$google['subject'])
                            throw new HttpException(409,'A different Google account is already linked.');
                        if (UserIdentity::where('email_norm',$google['email'])->where('user_id','!=',$user->id)->exists())
                            throw new HttpException(409,'Log in with your existing Orbit account, then link Google in Verified contacts.');
                        if (!$existing) {
                            UserIdentity::create(['user_id'=>$user->id,'provider'=>'google',
                                'provider_subject'=>$google['subject'],'email_norm'=>$google['email'],'verified_at'=>now()]);
                            $tokens->event($user->id,null,'identity.linked','google_authoritative_email');
                        }
                    } else {
                        if (UserIdentity::where('email_norm',$google['email'])->orWhere(function($q) use($google){
                            $q->where('provider','email')->where('provider_subject',$google['email']);
                        })->exists()) throw new HttpException(409,'Log in with your existing Orbit account, then link Google in Verified contacts.');
                        $user=OrbitUser::create(['status'=>'active']);
                        \App\Modules\Identity\Services\NewAccountPrivacy::initialize((string)$user->id);
                        UserIdentity::create(['user_id'=>$user->id,'provider'=>'google',
                            'provider_subject'=>$google['subject'],'email_norm'=>$google['email'],'verified_at'=>now()]);
                        if (str_ends_with($google['email'],'@gmail.com')) {
                            UserIdentity::create(['user_id'=>$user->id,'provider'=>'email',
                                'provider_subject'=>$google['email'],'email_norm'=>$google['email'],'verified_at'=>now()]);
                        }
                    }
                }
                if ($user->status!=='active') throw new HttpException(403,'This Orbit account is unavailable.');
                $device=OrbitDevice::where('user_id',$user->id)->where('device_public_id',$data['device_public_id'])->first();
                if ($device&&($device->revoked_at||$device->platform!==$data['platform']))
                    throw new HttpException(403,'This device is unavailable.');
                if (!$device) {
                    $hasTrusted=OrbitDevice::where('user_id',$user->id)->where('trust_state','trusted')->whereNull('revoked_at')->exists();
                    $device=OrbitDevice::create(['user_id'=>$user->id,'device_public_id'=>$data['device_public_id'],
                        'platform'=>$data['platform'],'name'=>$data['device_name'],
                        'trust_state'=>$hasTrusted?'pending':'trusted','approved_at'=>$hasTrusted?null:now()]);
                }
                $device->update(['last_seen_at'=>now()]);
                $result=$tokens->issue($user,$device,$request->ip());
                $tokens->event($user->id,$device->id,'auth.google_verified','google');
                return $result+['device_requires_registration'=>!$device->public_key,
                    'device_requires_approval'=>$device->trust_state!=='trusted',
                    'profile_required'=>!$user->username||!$user->display_name,
                    'profile_name'=>$google['name']];
            },3);
        } catch (UniqueConstraintViolationException) {
            throw new HttpException(409,'This identity is already registered. Sign in again or link Google from your existing account.');
        }
        return response()->json(['data'=>$result])->header('Cache-Control','no-store');
    }

    public function link(Request $request,FirebaseGoogleIdentity $firebase,TokenService $tokens): JsonResponse
    {
        $data=$request->validate(['id_token'=>['required','string','max:12000'],'expected_user_id'=>['required','uuid']]);
        $session=$request->attributes->get('orbit_session');
        if ($session->user_id!==$data['expected_user_id']) throw new HttpException(409,'Your Orbit account changed. Try again.');
        if ($session->created_at->lt(now()->subMinutes(10))) throw new HttpException(403,'Sign in again before linking Google.');
        $google=$firebase->verify($data['id_token']);
        try {
            DB::transaction(function() use($session,$google,$tokens) {
                $user=OrbitUser::whereKey($session->user_id)->lockForUpdate()->firstOrFail();
                if ($user->status!=='active'||$user->deletion_requested_at) throw new HttpException(403,'This Orbit account is unavailable.');
                $existing=UserIdentity::where('provider','google')->where('provider_subject',$google['subject'])->first();
                if ($existing) {
                    if ($existing->user_id!==$user->id) throw new HttpException(409,'This Google account is already linked.');
                    return;
                }
                if (UserIdentity::where('user_id','!=',$user->id)->where('email_norm',$google['email'])->exists()||
                    UserIdentity::where('user_id',$user->id)->where('provider','google')->exists())
                    throw new HttpException(409,'This Google account cannot be linked.');
                UserIdentity::create(['user_id'=>$user->id,'provider'=>'google','provider_subject'=>$google['subject'],
                    'email_norm'=>$google['email'],'verified_at'=>now()]);
                $tokens->event($user->id,$session->device_id,'identity.linked','google');
            },3);
        } catch (UniqueConstraintViolationException) { throw new HttpException(409,'This Google account cannot be linked.'); }
        return response()->json(['message'=>'Google account linked.'])->header('Cache-Control','no-store');
    }
}
