<?php

namespace App\Modules\Identity\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Firebase ID token verification, with current provider-account validation.
 * A custom RTDB token, Apple token, or client-supplied profile cannot sign in.
 */
final class FirebaseGoogleIdentity
{
    private const CERTS='https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com';

    private function invalid(?string $reason=null): never
    {
        if ($reason!==null) Log::warning('orbit.google.verification_rejected',['stage'=>$reason]);
        throw new HttpException(401,'Google verification failed. Sign in again.');
    }
    private function unavailable(): never { throw new HttpException(503,'Google verification is temporarily unavailable.'); }

    private function decode(string $value): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/D',$value)) $this->invalid();
        $raw=base64_decode(strtr($value,'-_','+/'),true);
        if ($raw===false) $this->invalid();
        return $raw;
    }

    private function certificates(string $url=self::CERTS,string $cacheKey='orbit:google:firebase-certs:v1',int $timeout=5): array
    {
        try {
            $cached=Cache::get($cacheKey);
            if (is_array($cached)&&$cached!==[]) return $cached;
            $response=Http::acceptJson()->withoutRedirecting()->connectTimeout(min(3,$timeout))->timeout($timeout)->get($url);
            if (!$response->successful()||!is_array($response->json())) $this->unavailable();
            $keys=$response->json();
            preg_match('/max-age=(\d+)/i',(string)$response->header('Cache-Control'),$age);
            $ttl=min(3600,max(0,(int)($age[1]??0)));
            if ($ttl>0) Cache::put($cacheKey,$keys,$ttl);
            return $keys;
        } catch (\Throwable) { $this->unavailable(); }
    }

    /** Android interactive Google proof. Exchange on the server, then apply
     * exactly the existing Firebase account and replay checks. */
    public function verifyAndroidGoogle(string $token): array
    {
        $apiKey=config('orbit_identity.google.api_key');
        if (config('orbit_identity.google.enabled')!==true||
            config('orbit_identity.google.android_server_exchange')!==true||
            !is_string($apiKey)||$apiKey==='') $this->unavailable();
        $parts=explode('.',$token);
        if (count($parts)!==3||strlen($token)>12000) $this->invalid('google_token_format');
        [$h,$p,$s]=$parts;
        try {
            $header=json_decode($this->decode($h),true,8,JSON_THROW_ON_ERROR);
            $claims=json_decode($this->decode($p),true,16,JSON_THROW_ON_ERROR);
            $signature=$this->decode($s);
        } catch (\Throwable) { $this->invalid('google_token_decode'); }
        $now=time();
        // Google may return a still-valid cached ID token. Its lifetime is
        // bounded below; the exchanged Firebase auth_time must still be fresh.
        if (!is_array($header)||!is_array($claims)||($header['alg']??null)!=='RS256'||
            !is_string($header['kid']??null)||!preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$header['kid'])||
            ($claims['aud']??null)!==config('orbit_identity.google.web_client_id')||
            !in_array($claims['iss']??null,['accounts.google.com','https://accounts.google.com'],true)||
            !is_int($claims['iat']??null)||$claims['iat']>$now+10||
            !is_int($claims['exp']??null)||$claims['exp']<=$now||$claims['exp']<=$claims['iat']||
            $claims['exp']-$claims['iat']>7200||
            !is_string($claims['sub']??null)||!preg_match('/^[0-9]{1,128}$/D',$claims['sub'])||
            ($claims['email_verified']??null)!==true||!is_string($claims['email']??null)||
            strlen($claims['email'])>190||!filter_var($claims['email'],FILTER_VALIDATE_EMAIL))
            $this->invalid('google_token_claims');
        $keys=$this->certificates('https://www.googleapis.com/oauth2/v1/certs','orbit:google:oidc-certs:v1',3);
        $cert=$keys[$header['kid']]??null;
        if (!is_string($cert)||openssl_verify($h.'.'.$p,$signature,$cert,OPENSSL_ALGO_SHA256)!==1) $this->invalid('google_token_signature');
        // Hash the signed input rather than the potentially noncanonical signature encoding.
        $replay='orbit:google:oidc-assertion:'.hash('sha256',$h.'.'.$p);
        if (Cache::has($replay)) throw new HttpException(409,'Google verification was already used. Sign in again.');
        try {
            $response=Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(5)
                ->post('https://identitytoolkit.googleapis.com/v1/accounts:signInWithIdp?key='.rawurlencode($apiKey),[
                    'postBody'=>http_build_query(['id_token'=>$token,'providerId'=>'google.com'],'','&',PHP_QUERY_RFC3986),
                    'requestUri'=>'https://'.config('orbit_identity.google.project_id').'.firebaseapp.com',
                    'returnSecureToken'=>true,
                    'returnIdpCredential'=>false,
                ]);
        } catch (\Throwable) {
            Log::warning('orbit.google.verification_rejected',['stage'=>'idp_transport']);
            $this->unavailable();
        }
        if (!$response->successful()) {
            // Never log Google's raw error body: it can contain credential details.
            $code=explode(':',(string)$response->json('error.message',''),2)[0];
            $allowed=['INVALID_IDP_RESPONSE','INVALID_ID_TOKEN','INVALID_CREDENTIAL','INVALID_ORIGIN',
                'UNAUTHORIZED_DOMAIN','OPERATION_NOT_ALLOWED','USER_DISABLED','EMAIL_EXISTS',
                'FEDERATED_USER_ID_ALREADY_LINKED','INVALID_API_KEY','API_KEY_INVALID',
                'MISSING_OR_INVALID_NONCE','TOO_MANY_ATTEMPTS_TRY_LATER','PROJECT_NOT_FOUND',
                'MISSING_CLIENT_IDENTIFIER','INVALID_OAUTH_CLIENT_ID','INVALID_REQUEST_URI'];
            Log::warning('orbit.google.verification_rejected',['stage'=>'idp_exchange',
                'http_status'=>$response->status(),'provider_code'=>in_array($code,$allowed,true)?$code:'OTHER']);
            if ($response->status()===400||$response->status()===401) $this->invalid();
            $this->unavailable();
        }
        $firebaseToken=$response->json('idToken');
        if ($response->json('needConfirmation')===true||!is_string($firebaseToken)||$firebaseToken==='') $this->invalid('idp_missing_or_unconfirmed_token');
        try {
            $identity=$this->verify($firebaseToken);
        } catch (HttpException $e) {
            Log::warning('orbit.google.verification_rejected',['stage'=>'firebase_token_verification','http_status'=>$e->getStatusCode()]);
            throw $e;
        }
        if ($identity['subject']!==$claims['sub']||$identity['email']!==strtolower($claims['email'])) $this->invalid('provider_identity_mismatch');
        if (!Cache::add($replay,true,max(1,$claims['exp']-time())))
            throw new HttpException(409,'Google verification was already used. Sign in again.');
        return $identity;
    }

    public function verify(string $token): array
    {
        $project=config('orbit_identity.google.project_id');
        $apiKey=config('orbit_identity.google.api_key');
        if (config('orbit_identity.google.enabled')!==true||!is_string($project)||$project===''||
            !is_string($apiKey)||$apiKey==='') $this->unavailable();
        $parts=explode('.',$token);
        if (count($parts)!==3||strlen($token)>12000) $this->invalid();
        [$h,$p,$s]=$parts;
        try {
            $header=json_decode($this->decode($h),true,8,JSON_THROW_ON_ERROR);
            $claims=json_decode($this->decode($p),true,16,JSON_THROW_ON_ERROR);
            $signature=$this->decode($s);
        } catch (\Throwable) { $this->invalid(); }
        $now=time();
        $firebase=$claims['firebase']??null;
        $subjects=is_array($firebase)?($firebase['identities']['google.com']??null):null;
        $subject=is_array($subjects)&&count($subjects)===1?($subjects[0]??null):null;
        $email=$claims['email']??null;
        $uid=$claims['sub']??null;
        if (!is_array($header)||!is_array($claims)||($header['alg']??null)!=='RS256'||
            !is_string($header['kid']??null)||!preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$header['kid'])||
            ($claims['aud']??null)!==$project||($claims['iss']??null)!=='https://securetoken.google.com/'.$project||
            !is_string($uid)||strlen($uid)<1||strlen($uid)>128||
            !is_int($claims['exp']??null)||$claims['exp']<=$now||
            !is_int($claims['iat']??null)||$claims['iat']>$now+10||
            !is_int($claims['auth_time']??null)||$claims['auth_time']>$now+10||
            $claims['auth_time']<$now-300||$claims['iat']<$claims['auth_time']||
            $claims['exp']<=$claims['iat']||($claims['email_verified']??null)!==true||
            !is_string($email)||strlen($email)>190||!filter_var($email,FILTER_VALIDATE_EMAIL)||
            !is_array($firebase)||($firebase['sign_in_provider']??null)!=='google.com'||
            isset($firebase['tenant'])||!is_string($subject)||!preg_match('/^[0-9]{1,128}$/D',$subject))
            $this->invalid('firebase_token_claims');
        $keys=$this->certificates();
        // Unknown key IDs fail closed; the cache expires within Google's TTL.
        $cert=$keys[$header['kid']]??null;
        if (!is_string($cert)||openssl_verify($h.'.'.$p,$signature,$cert,OPENSSL_ALGO_SHA256)!==1) $this->invalid('firebase_token_signature');

        // Firebase's own account lookup validates the presented ID token and
        // returns the current account record; reject disabled, revoked and
        // unlinked identities. Never send the token to an arbitrary host.
        try {
            $response=Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(6)
                ->post('https://identitytoolkit.googleapis.com/v1/accounts:lookup?key='.rawurlencode($apiKey),['idToken'=>$token]);
        } catch (\Throwable) { $this->unavailable(); }
        if ($response->status()===400||$response->status()===401) $this->invalid('firebase_account_lookup');
        if (!$response->successful()) $this->unavailable();
        $users=$response->json('users');
        $user=is_array($users)&&count($users)===1?$users[0]:null;
        if (!is_array($user)||($user['localId']??null)!==$uid||
            ($user['disabled']??false)!==false||($user['emailVerified']??false)!==true||
            strtolower((string)($user['email']??''))!==strtolower($email)||
            !isset($user['validSince'])||!ctype_digit((string)$user['validSince'])||
            (int)$user['validSince']>$claims['auth_time']) $this->invalid('firebase_account_state');
        $linked=false;
        foreach (($user['providerUserInfo']??[]) as $provider) {
            if (($provider['providerId']??null)==='google.com'&&
                (($provider['rawId']??$provider['federatedId']??null)===$subject)) $linked=true;
        }
        if (!$linked) $this->invalid('firebase_provider_link');
        // Shared cache store is already required for Orbit's rate limits.
        // Consume each verified assertion once; never store raw provider tokens.
        if (!Cache::add('orbit:google:assertion:'.hash('sha256',$token),true,max(1,$claims['exp']-$now)))
            throw new HttpException(409,'Google verification was already used. Sign in again.');
        $name=is_string($claims['name']??null)?mb_substr(trim($claims['name']),0,120):'';
        return ['subject'=>$subject,'email'=>strtolower($email),'name'=>$name];
    }
}
