<?php
namespace Tests\Feature;
use App\Models\OrbitUser;
use App\Models\UserIdentity;
use App\Models\OrbitDevice;
use App\Modules\Identity\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OrbitGoogleIdentityTest extends TestCase {
    use RefreshDatabase;
    private string $publicKey='';
    private array $providerAccount=[];
    private string $googlePublicKey='';
    private string $exchangedFirebaseToken='';
    protected function setUp(): void {
        parent::setUp();
        Http::fake(function($request){
            if($request->url()==='https://www.googleapis.com/oauth2/v1/certs')
                return Http::response(['google-test-key'=>$this->googlePublicKey],200,['Cache-Control'=>'max-age=300']);
            if(str_starts_with($request->url(),'https://identitytoolkit.googleapis.com/v1/accounts:signInWithIdp?')){
                parse_str($request['postBody'],$body);
                $this->assertSame('google.com',$body['providerId']??null);
                $this->assertNotEmpty($body['id_token']??null);
                $this->assertSame('https://orbit-app-4cb36.firebaseapp.com',$request['requestUri']);
                $this->assertTrue($request['returnSecureToken']);
                return Http::response(['idToken'=>$this->exchangedFirebaseToken]);
            }
            if(str_starts_with($request->url(),'https://www.googleapis.com/robot/v1/metadata/x509/'))
                return Http::response(['test-key'=>$this->publicKey],200,['Cache-Control'=>'max-age=300']);
            if(str_starts_with($request->url(),'https://identitytoolkit.googleapis.com/v1/accounts:lookup?'))
                return Http::response(['users'=>[$this->providerAccount]]);
            throw new \RuntimeException('Unexpected HTTP request');
        });
    }
    private function proof(array $overrides=[],array $accountOverrides=[]): string {
        config(['orbit_identity.google.enabled'=>true,'orbit_identity.google.project_id'=>'orbit-app-4cb36','orbit_identity.google.api_key'=>'test-public-key']);
        Cache::forget('orbit:google:firebase-certs:v1');
        $key=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
        $public=openssl_pkey_get_details($key)['key'];
        $now=time();
        $claims=array_replace(['aud'=>'orbit-app-4cb36','iss'=>'https://securetoken.google.com/orbit-app-4cb36',
            'sub'=>'firebase-user','iat'=>$now,'auth_time'=>$now,'exp'=>$now+3600,
            'email'=>'test@gmail.com','email_verified'=>true,'name'=>'Test User',
            'firebase'=>['sign_in_provider'=>'google.com','identities'=>['google.com'=>['123456789']]]],$overrides);
        $encode=fn($v)=>rtrim(strtr(base64_encode($v),'+/','-_'),'=');
        $message=$encode(json_encode(['alg'=>'RS256','kid'=>'test-key'])).'.'.$encode(json_encode($claims));
        openssl_sign($message,$signature,$key,OPENSSL_ALGO_SHA256);
        $this->publicKey=$public;
        $this->providerAccount=array_replace([
            'localId'=>'firebase-user','email'=>'test@gmail.com','emailVerified'=>true,
            'validSince'=>(string)($now-1),'providerUserInfo'=>[['providerId'=>'google.com','rawId'=>'123456789']]],$accountOverrides);
        return $message.'.'.$encode($signature);
    }
    private function googleProof(array $overrides=[]): string {
        config(['orbit_identity.google.android_server_exchange'=>true,
            'orbit_identity.google.web_client_id'=>'test-web-client']);
        Cache::forget('orbit:google:oidc-certs:v1');
        $key=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
        $this->googlePublicKey=openssl_pkey_get_details($key)['key'];
        $now=time();
        $claims=array_replace(['aud'=>'test-web-client','iss'=>'https://accounts.google.com',
            'sub'=>'123456789','iat'=>$now,'exp'=>$now+3600,'email'=>'test@gmail.com','email_verified'=>true],$overrides);
        $encode=fn($v)=>rtrim(strtr(base64_encode($v),'+/','-_'),'=');
        $message=$encode(json_encode(['alg'=>'RS256','kid'=>'google-test-key'])).'.'.$encode(json_encode($claims));
        openssl_sign($message,$signature,$key,OPENSSL_ALGO_SHA256);
        return $message.'.'.$encode($signature);
    }
    private function androidExchange(string $proof,string $platform='android') {
        return $this->postJson('/api/v1/auth/google',['id_token'=>$proof,'token_type'=>'google',
            'device_public_id'=>(string)Str::uuid(),'platform'=>$platform,'device_name'=>'Test']);
    }
    public function test_android_exchange_preserves_identity_and_rejects_google_replay(): void {
        $this->exchangedFirebaseToken=$this->proof();
        $google=$this->googleProof();
        $this->androidExchange($google)->assertOk()->assertJsonPath('data.device_requires_registration',true);
        $this->assertDatabaseHas('user_identities',['provider'=>'google','provider_subject'=>'123456789']);
        // Even if a replay could obtain a different fresh Firebase token, the Google assertion cannot issue a second session.
        $this->exchangedFirebaseToken=$this->proof();
        $this->androidExchange($google)->assertConflict();
        $this->assertDatabaseCount('orbit_users',1);
        $this->assertDatabaseCount('orbit_sessions',1);
        Http::assertSentCount(4); // two certificate fetches, exchange, current account lookup.
    }
    public function test_android_exchange_accepts_valid_cached_google_token_but_requires_fresh_firebase_proof(): void {
        $this->exchangedFirebaseToken=$this->proof();
        $this->androidExchange($this->googleProof(['iat'=>time()-600]))->assertOk();
        $this->exchangedFirebaseToken=$this->proof(['auth_time'=>time()-600]);
        $this->androidExchange($this->googleProof())->assertUnauthorized();
        $this->androidExchange($this->googleProof(['iat'=>time()-3700,'exp'=>time()-100]))->assertUnauthorized();
        $this->assertDatabaseCount('orbit_sessions',1);
    }
    public function test_android_exchange_rejects_wrong_audience_and_ios_and_disabled_switch(): void {
        $this->exchangedFirebaseToken=$this->proof();
        $this->androidExchange($this->googleProof(['aud'=>'other-client']))->assertUnauthorized();
        $google=$this->googleProof();
        $this->androidExchange($google,'ios')->assertUnprocessable();
        config(['orbit_identity.google.android_server_exchange'=>false]);
        $this->androidExchange($google)->assertStatus(503);
        Http::assertNothingSent();
        $this->assertDatabaseCount('orbit_sessions',0);
    }
    public function test_android_exchange_rejects_invalid_signature_and_mismatched_or_disabled_firebase_account(): void {
        $this->exchangedFirebaseToken=$this->proof();
        $google=$this->googleProof();
        $parts=explode('.',$google);
        $parts[2]=str_repeat('A',strlen($parts[2]));
        $this->androidExchange(implode('.',$parts))->assertUnauthorized();
        $this->androidExchange($this->googleProof(['sub'=>'987654321']))->assertUnauthorized();
        $this->exchangedFirebaseToken=$this->proof([],['disabled'=>true]);
        $this->androidExchange($this->googleProof())->assertUnauthorized();
        $this->assertDatabaseCount('orbit_sessions',0);
    }
    private function login(string $proof,?string $device=null) {
        return $this->postJson('/api/v1/auth/google',['id_token'=>$proof,'device_public_id'=>$device??(string)Str::uuid(),
            'platform'=>'android','device_name'=>'Test']);
    }
    public function test_google_creates_trusted_registration_and_rejects_replay(): void {
        $proof=$this->proof();
        $data=$this->login($proof)->assertOk()->assertJsonPath('data.device_requires_registration',true)
            ->assertJsonPath('data.profile_required',true)->json('data');
        $this->withToken($data['access_token'])->getJson('/api/v1/me')->assertForbidden();
        $this->login($proof)->assertConflict();
        $this->assertDatabaseCount('orbit_users',1);
        $this->assertDatabaseCount('orbit_sessions',1);
    }
    public function test_wrong_project_custom_token_and_disabled_account_fail_closed(): void {
        $this->login($this->proof(['aud'=>'another-project']))->assertUnauthorized();
        $this->login($this->proof(['firebase'=>['sign_in_provider'=>'custom']]))->assertUnauthorized();
        $this->login($this->proof([],['disabled'=>true]))->assertUnauthorized();
        $this->assertDatabaseCount('orbit_sessions',0);
    }
    public function test_verified_gmail_auto_links_without_bypassing_device_approval(): void {
        $user=OrbitUser::create(['status'=>'active','display_name'=>'Test','username'=>'test_user']);
        UserIdentity::create(['user_id'=>$user->id,'provider'=>'email','provider_subject'=>'test@gmail.com',
            'email_norm'=>'test@gmail.com','verified_at'=>now()]);
        OrbitDevice::create(['user_id'=>$user->id,'device_public_id'=>(string)Str::uuid(),'platform'=>'android',
            'name'=>'Trusted','trust_state'=>'trusted','public_key'=>base64_encode(random_bytes(32)),'approved_at'=>now()]);
        $this->login($this->proof())->assertOk()->assertJsonPath('data.device_requires_approval',true)
            ->assertJsonPath('data.user.id',$user->id);
        $this->assertDatabaseCount('orbit_users',1);
        $this->assertDatabaseHas('user_identities',['user_id'=>$user->id,'provider'=>'google','provider_subject'=>'123456789']);
    }
    public function test_external_email_needs_explicit_trusted_link(): void {
        $user=OrbitUser::create(['status'=>'active','display_name'=>'Test','username'=>'test_user']);
        UserIdentity::create(['user_id'=>$user->id,'provider'=>'email','provider_subject'=>'test@example.com',
            'email_norm'=>'test@example.com','verified_at'=>now()]);
        $this->login($this->proof(['email'=>'test@example.com'],['email'=>'test@example.com']))->assertConflict();
        $this->assertDatabaseCount('orbit_users',1);
        $this->assertDatabaseCount('orbit_sessions',0);
    }
    public function test_existing_different_google_identity_is_not_replaced(): void {
        $user=OrbitUser::create(['status'=>'active']);
        UserIdentity::create(['user_id'=>$user->id,'provider'=>'email','provider_subject'=>'test@gmail.com','email_norm'=>'test@gmail.com','verified_at'=>now()]);
        UserIdentity::create(['user_id'=>$user->id,'provider'=>'google','provider_subject'=>'987654321','email_norm'=>'test@gmail.com','verified_at'=>now()]);
        $this->login($this->proof())->assertConflict();
        $this->assertDatabaseCount('orbit_sessions',0);
    }
}
