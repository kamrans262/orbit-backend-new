<?php
namespace Tests\Feature;

use App\Models\OrbitDevice;
use App\Models\OrbitUser;
use App\Modules\Identity\Services\TokenService;
use App\Modules\Safety\Services\SosPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OrbitCircleOnboardingPermissionTest extends TestCase
{
    use RefreshDatabase;
    public function test_reviewed_scoped_permissions_and_sos_push_opt_out(): void
    {
        config(['orbit_circle.enabled'=>true,'orbit_circle.consumer_enabled.moments'=>true,
            'orbit_moments.enabled'=>true,'orbit_sos.enabled'=>true]);
        $user=OrbitUser::create(['status'=>'active','display_name'=>'Owner','username'=>'owner']);
        $device=OrbitDevice::create(['user_id'=>$user->id,'device_public_id'=>(string)Str::uuid(),
            'platform'=>'android','name'=>'Test','trust_state'=>'trusted','approved_at'=>now(),
            'public_key'=>base64_encode(random_bytes(32))]);
        $tokens=app(TokenService::class)->issue($user,$device,null);
        $this->withToken($tokens['access_token']);
        $circle=$this->postJson('/api/v1/circles',['name'=>'Family'],['Idempotency-Key'=>(string)Str::uuid()])
            ->assertSuccessful()->json('data.id');
        $url='/api/v1/circles/'.$circle.'/onboarding-permissions';
        $this->getJson($url)->assertOk()->assertJsonPath('data.moments_enabled',false)
            ->assertJsonPath('data.sos_enabled',true);
        $this->putJson($url,['permission'=>'moments','enabled'=>true,'confirm'=>true])->assertUnprocessable();
        $this->patchJson('/api/v1/me/preferences/privacy',['moment_default_audience'=>'My Circle'])->assertOk();
        $this->putJson($url,['permission'=>'moments','enabled'=>true,'confirm'=>true])
            ->assertOk()->assertJsonPath('data.moments_enabled',true);
        $this->putJson($url,['permission'=>'moments','enabled'=>false,'confirm'=>true])
            ->assertOk()->assertJsonPath('data.moments_enabled',false);
        $this->putJson($url,['permission'=>'sos_push','enabled'=>false,'confirm'=>true])
            ->assertOk()->assertJsonPath('data.sos_enabled',false);
        $policy=app(SosPolicy::class);
        $incident=(object)['circle_id'=>$circle];
        $this->assertFalse($policy->circlePushAllowed($incident,(object)['source'=>'circle','user_id'=>$user->id]));
        $this->assertTrue($policy->circlePushAllowed($incident,(object)['source'=>'trusted','user_id'=>$user->id]));
        $this->putJson($url,['permission'=>'sos_push','enabled'=>true,'confirm'=>true])
            ->assertOk()->assertJsonPath('data.sos_enabled',true);
        $this->getJson('/api/v1/circles/'.Str::uuid().'/onboarding-permissions')->assertNotFound();
    }
}
