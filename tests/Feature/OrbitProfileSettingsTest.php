<?php

namespace Tests\Feature;

use App\Models\OrbitUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OrbitProfileSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(string $email): array
    {
        $key = (string) config('app.key');
        $secret = hash('sha256', $key.'|orbit-otp-v1', true);
        $id = (string) Str::uuid();
        $code = '473926';
        $digest = hash_hmac('sha256', 'email|'.strtolower($email), $secret);
        DB::table('otp_challenges')->insert([
            'id' => $id, 'channel' => 'email', 'purpose' => 'signup',
            'recipient_hash' => $digest,
            'code_hash' => hash_hmac('sha256', $id.'|'.$code, $secret),
            'expires_at' => now()->addMinutes(5), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $result = $this->postJson('/api/v1/auth/otp/verify', [
            'channel' => 'email', 'purpose' => 'signup', 'recipient' => $email, 'code' => $code,
            'device_public_id' => (string) Str::uuid(),
            'platform' => 'android', 'device_name' => 'Profile test phone',
        ])->assertOk()->json('data');
        $this->withToken($result['access_token'])->postJson('/api/v1/devices/register', [
            'public_key' => base64_encode(random_bytes(32)),
        ])->assertOk();

        return $result;
    }

    public function test_expanded_privacy_values_round_trip_without_automatic_location_sharing(): void
    {
        $session = $this->signIn('privacy-audit@example.test');
        $this->withToken($session['access_token'])
            ->patchJson('/api/v1/me/preferences/privacy', [
                'presence_visibility'=>'Everyone', 'activity_visibility'=>'Everyone',
                'ping_eligibility'=>'Everyone', 'message_eligibility'=>'Everyone',
                'moment_default_audience'=>'All Friends',
            ])->assertOk()->assertJsonPath('data.activity_visibility','Everyone')
            ->assertJsonPath('data.moment_default_audience','All Friends')
            ->assertJsonPath('data.ghost_mode_enabled',false)
            ->assertJsonPath('data.location_sharing_enabled',true);
        $this->getJson('/api/v1/me/preferences/privacy')
            ->assertOk()->assertJsonPath('data.presence_visibility','Everyone')
            ->assertJsonPath('data.message_eligibility','Everyone');
        $this->patchJson('/api/v1/me/preferences/privacy',['location_visibility'=>'Everyone'])
            ->assertOk()->assertJsonPath('data.location_visibility','Everyone')
            ->assertJsonPath('data.location_sharing_enabled',true);
    }

    public function test_profile_requires_a_trusted_authenticated_session(): void
    {
        $this->getJson('/api/v1/me/profile')->assertUnauthorized();
        $this->withToken('invalid.token')->getJson('/api/v1/me/preferences/privacy')->assertUnauthorized();
    }

    public function test_profile_save_persists_bio_and_rejects_invalid_username_or_external_fields(): void
    {
        $session = $this->signIn('owner@example.test');
        $this->withToken($session['access_token'])->getJson('/api/v1/me/profile')
            ->assertOk()->assertJsonPath('data.bio', null);
        $data = ['display_name' => 'First Person', 'username' => 'person.one', 'bio' => 'Hello Orbit'];
        $this->patchJson('/api/v1/me/profile', $data)->assertOk()
            ->assertJsonPath('data.username', 'person.one')->assertJsonPath('data.bio', 'Hello Orbit');
        $this->getJson('/api/v1/me/profile')->assertJsonPath('data.bio', 'Hello Orbit');
        $fields = DB::table('orbit_identity_events')
            ->where('user_id', $session['user']['id'])
            ->where('action', 'settings.profile_updated')
            ->pluck('reason_code')->all();
        $this->assertEqualsCanonicalizing(['display_name', 'username', 'bio'], $fields);
        $this->assertNotContains('Hello Orbit', $fields);
        $this->assertNotContains('First Person', $fields);
        $this->patchJson('/api/v1/me/profile', [
            'display_name' => 'Another Name', 'username' => 'bad space',
        ])->assertUnprocessable();
        $this->patchJson('/api/v1/me/profile', [
            'display_name' => 'Another Name', 'username' => 'person.one',
            'bio' => str_repeat('x', 281),
        ])->assertUnprocessable();
        $this->patchJson('/api/v1/me/profile', [
            'display_name' => 'Another Name', 'username' => 'person.one',
            'status' => 'active', 'password_hash' => 'exposed',
        ])->assertOk()->assertJsonMissingPath('data.password_hash');
        $this->assertNotSame('exposed', OrbitUser::findOrFail($session['user']['id'])->password_hash);
    }

    public function test_https_profile_photo_is_current_owner_or_friend_only_without_media_envelopes(): void
    {
        if (!function_exists('imagecreatetruecolor')) $this->markTestSkipped('GD is required for profile photo normalization.');
        $owner=$this->signIn('photo-https-owner@example.test');
        $friend=$this->signIn('photo-https-friend@example.test');
        $ownerId=$owner['user']['id'];$friendId=$friend['user']['id'];
        $image=imagecreatetruecolor(32,32);
        ob_start();imagejpeg($image);$bytes=ob_get_clean();imagedestroy($image);
        $data=['display_name'=>'Photo Owner','username'=>'photo.https.owner',
            'profile_photo_base64'=>base64_encode($bytes)];
        config()->set('orbit_media.enabled',false);
        $result=$this->withToken($owner['access_token'])->patchJson('/api/v1/me/profile',$data)
            ->assertOk()->assertJsonPath('data.avatar_transport','https')->json('data');
        $id=$result['avatar_media_id'];$path='/api/v1/profile-photos/'.$id;
        $this->assertDatabaseHas('profile_photos',['id'=>$id,'user_id'=>$ownerId]);
        $this->assertDatabaseMissing('media_objects',['id'=>$id]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.id',$id)->assertJsonPath('data.mime','image/jpeg');
        $this->withToken('invalid.token')->getJson($path)->assertUnauthorized();
        $this->withToken($friend['access_token'])->getJson($path)->assertNotFound();
        $pair=[$ownerId,$friendId];sort($pair,SORT_STRING);
        DB::table('friendships')->insert(['user_low_id'=>$pair[0],'user_high_id'=>$pair[1],'created_at'=>now()]);
        $this->getJson($path)->assertOk();
        $this->assertSame($id,app(\App\Modules\Media\Services\ProfileAvatarAccess::class)
            ->reference($ownerId,$friendId,$friend['device']['id']));
        DB::table('blocks')->insert(['blocker_id'=>$ownerId,'blocked_id'=>$friendId,'reason_code'=>null,'created_at'=>now()]);
        $this->getJson($path)->assertNotFound();
        $updated=$this->withToken($owner['access_token'])->patchJson('/api/v1/me/profile',$data)->assertOk()->json('data.avatar_media_id');
        $this->assertNotSame($id,$updated);
        $this->getJson($path)->assertNotFound();
        $this->getJson('/api/v1/profile-photos/'.$updated)->assertOk();
        $this->patchJson('/api/v1/me/profile',[...$data,'profile_photo_base64'=>base64_encode('invalid')])->assertUnprocessable();
    }

    public function test_avatar_requires_private_ready_owner_media_and_an_active_device_envelope(): void
    {
        $session=$this->signIn('avatar-owner@example.test');
        $id=$session['user']['id'];
        $device=$session['device']['id'];
        $token=$session['access_token'];
        config()->set('orbit_media.enabled',true);
        $name=['display_name'=>'Avatar Owner','username'=>'avatar.owner'];
        $random=(string)Str::uuid();
        $this->withToken($token)->patchJson('/api/v1/me/profile',
            [...$name,'avatar_media_id'=>$random])->assertNotFound();
        $this->assertNull(DB::table('orbit_users')->where('id',$id)->value('avatar_media_id'));

        $avatar=(string)Str::uuid();
        DB::table('media_objects')->insert([
            'id'=>$avatar,'owner_user_id'=>$id,'purpose'=>'avatar',
            'kind'=>'image','declared_mime'=>'image/jpeg',
            'cipher_suite'=>'aes256gcm-v1',
            'object_key'=>'orbit-private/v1/'.$avatar,
            'state'=>'ready','ready_at'=>now(),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $this->patchJson('/api/v1/me/profile',
            [...$name,'avatar_media_id'=>$avatar])->assertNotFound();
        $grant=(string)Str::uuid();
        DB::table('media_audience_grants')->insert([
            'id'=>$grant,'media_id'=>$avatar,'issuer_user_id'=>$id,
            'recipient_user_id'=>$id,'audience_kind'=>'only_me',
            'policy_version'=>1,'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::table('media_device_key_envelopes')->insert([
            'id'=>(string)Str::uuid(),'media_id'=>$avatar,'grant_id'=>$grant,
            'recipient_device_id'=>$device,'variant'=>'original',
            'key_version'=>'v1','algorithm'=>'x25519-hkdfsha256-aes256gcm-v1',
            'wrapped_key_ciphertext'=>str_repeat('x',80),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $this->patchJson('/api/v1/me/profile',
            [...$name,'avatar_media_id'=>$avatar])->assertOk()
            ->assertJsonPath('data.avatar_media_id',$avatar);
        $this->getJson('/api/v1/me/profile')->assertJsonPath('data.avatar_media_id',$avatar);
        $this->assertDatabaseHas('media_references',[
            'media_id'=>$avatar,'owner_user_id'=>$id,'consumer_type'=>'avatar',
            'consumer_id'=>$id,'released_at'=>null,
        ]);
        $this->patchJson('/api/v1/me/profile',$name)->assertOk()
            ->assertJsonPath('data.avatar_media_id',$avatar);
        $this->patchJson('/api/v1/me/profile',
            [...$name,'avatar_media_id'=>null])->assertOk()
            ->assertJsonPath('data.avatar_media_id',null);
        $this->assertDatabaseHas('media_references',['media_id'=>$avatar,
            'consumer_type'=>'avatar','consumer_id'=>$id]);
        $this->assertNotNull(DB::table('media_references')
            ->where('media_id',$avatar)->value('released_at'));
    }

    public function test_profile_avatar_rejects_unenabled_media_and_external_urls(): void
    {
        $session=$this->signIn('avatar-disabled@example.test');
        $name=['display_name'=>'Avatar Owner','username'=>'avatar.owner'];
        $this->withToken($session['access_token'])->patchJson('/api/v1/me/profile',
            [...$name,'avatar_media_id'=>'https://example.com/a.jpg'])
            ->assertUnprocessable()->assertJsonValidationErrors('avatar_media_id');
        config()->set('orbit_media.enabled',false);
        $this->patchJson('/api/v1/me/profile',
            [...$name,'avatar_media_id'=>(string)Str::uuid()])->assertStatus(503);
        $this->patchJson('/api/v1/me/profile',$name)->assertOk()
            ->assertJsonPath('data.avatar_media_id',null);
    }

    public function test_username_unique_per_account_and_current_name_may_be_reused(): void
    {
        $first = $this->signIn('first@example.test');
        $this->withToken($first['access_token'])->patchJson('/api/v1/me/profile',
            ['display_name' => 'First Person', 'username' => 'Already.Name'])->assertOk();
        $second = $this->signIn('second@example.test');
        $this->withToken($second['access_token'])->patchJson('/api/v1/me/profile',
            ['display_name' => 'Second Person', 'username' => 'Already.Name'])->assertUnprocessable()
            ->assertJsonValidationErrors('username');
        $this->withToken($first['access_token'])->patchJson('/api/v1/me/profile',
            ['display_name' => 'First Person', 'username' => 'Already.Name'])->assertOk();
    }

    public function test_notification_settings_are_scoped_and_survive_reload(): void
    {
        $first = $this->signIn('notify-one@example.test');
        $this->withToken($first['access_token'])->getJson('/api/v1/me/preferences/notifications')
            ->assertOk()->assertJsonPath('data.push_notifications_enabled', false)
            ->assertJsonPath('data.sos_alerts_enabled', true);
        $this->patchJson('/api/v1/me/preferences/notifications', [
            'ping_notifications_enabled' => true, 'sound_enabled' => false,
        ])->assertOk()->assertJsonPath('data.ping_notifications_enabled', true);
        $this->getJson('/api/v1/me/preferences/notifications')
            ->assertJsonPath('data.sound_enabled', false)
            ->assertJsonPath('data.sos_alerts_enabled', true);
        $this->patchJson('/api/v1/me/preferences/notifications', [
            'ping_notifications_enabled' => 'invalid',
        ])->assertUnprocessable();

        $second = $this->signIn('notify-two@example.test');
        $this->withToken($second['access_token'])->getJson('/api/v1/me/preferences/notifications')
            ->assertJsonPath('data.ping_notifications_enabled', false);
    }

    public function test_new_account_discovery_defaults_require_review_and_ghost_mode_disables_sharing(): void
    {
        $session = $this->signIn('privacy@example.test');
        $this->withToken($session['access_token'])->getJson('/api/v1/me/preferences/privacy')
            ->assertOk()->assertJsonPath('data.location_visibility', 'Everyone')
            ->assertJsonPath('data.location_activity', 'Active')
            ->assertJsonPath('data.location_sharing_enabled', true)
            ->assertJsonPath('data.ghost_mode_enabled', false)
            ->assertJsonPath('data.presence_visibility', 'Nobody')
            ->assertJsonPath('data.moment_default_audience', 'Nobody');
        $this->getJson('/api/v1/location/capabilities')->assertOk()
            ->assertJsonPath('data.global.visibility','Everyone')
            ->assertJsonPath('data.sharing_active_by_default',false);
        $this->getJson('/api/v1/me/location/shares')->assertOk()
            ->assertJsonCount(0,'data.shares');
        $this->postJson('/api/v1/me/location/samples',[
            'latitude'=>31.58,'longitude'=>74.33,'accuracy_m'=>10,'observed_at'=>now()->toIso8601String(),
        ])->assertForbidden();
        $this->getJson('/api/v1/me/social/discovery')->assertOk()
            ->assertJsonPath('data.discoverable',true)
            ->assertJsonPath('data.allow_friend_requests',true);
        $this->patchJson('/api/v1/me/preferences/privacy', [
            'ghost_mode_enabled' => true,'location_sharing_enabled' => true,
        ])->assertOk()->assertJsonPath('data.location_sharing_enabled', false);
        $this->patchJson('/api/v1/me/preferences/privacy', [
            'location_visibility' => 'Friends', 'ghost_mode_enabled' => false,
            'location_sharing_enabled' => true,
        ])->assertJsonPath('data.location_sharing_enabled', true);
        $this->patchJson('/api/v1/me/preferences/privacy', [
            'ghost_mode_enabled' => true,
        ])->assertJsonPath('data.location_sharing_enabled', false);
        $this->getJson('/api/v1/me/preferences/privacy')
            ->assertJsonPath('data.ghost_mode_enabled', true)
            ->assertJsonPath('data.location_sharing_enabled', false);
        $this->patchJson('/api/v1/me/preferences/privacy', [
            'location_visibility' => 'Public',
        ])->assertUnprocessable();
    }

    public function test_privacy_controls_and_audit_log_do_not_record_private_values(): void
    {
        $tokens = $this->signIn('privacy-audit@example.test');
        $this->withToken($tokens['access_token'])
            ->patchJson('/api/v1/me/preferences/privacy', [
                'presence_visibility' => 'Friends',
                'activity_visibility' => 'My Circle',
                'read_receipts_enabled' => true,
                'moment_default_audience' => 'Selected People',
            ])->assertOk()
            ->assertJsonPath('data.presence_visibility', 'Friends')
            ->assertJsonPath('data.read_receipts_enabled', true);
        $this->getJson('/api/v1/me/preferences/privacy')
            ->assertJsonPath('data.activity_visibility', 'My Circle');
        $this->patchJson('/api/v1/me/preferences/privacy', [
            'message_eligibility' => 'Public',
        ])->assertUnprocessable()->assertJsonValidationErrors('message_eligibility');
        $event = DB::table('orbit_identity_events')->where('action', 'settings.privacy_updated')
            ->orderByDesc('created_at')->first();
        $this->assertNotNull($event);
        $this->assertContains($event->reason_code, ['presence_visibility', 'activity_visibility', 'read_receipts_enabled', 'moment_default_audience']);
        $this->assertStringNotContainsString('Friends', $event->reason_code);
        $this->assertStringNotContainsString('My Circle', $event->reason_code);
    }

    public function test_user_locale_and_timezone_are_independent_private_settings(): void
    {
        $first = $this->signIn('general-one@example.test');
        $this->withToken($first['access_token'])->getJson('/api/v1/me/preferences/general')
            ->assertOk()->assertJsonPath('data.timezone', 'UTC');
        $this->patchJson('/api/v1/me/preferences/general', [
            'locale' => 'en-PK', 'timezone' => 'Asia/Karachi',
        ])->assertOk()->assertJsonPath('data.locale', 'en-PK')
            ->assertJsonPath('data.timezone', 'Asia/Karachi');
        $this->patchJson('/api/v1/me/preferences/general', [
            'timezone' => 'Invalid/Zone',
        ])->assertUnprocessable();
        $second = $this->signIn('general-two@example.test');
        $this->withToken($second['access_token'])->getJson('/api/v1/me/preferences/general')
            ->assertJsonPath('data.timezone', 'UTC');
    }

    public function test_deletion_request_is_restricted_reversible_and_does_not_claim_erasure(): void
    {
        $first = $this->signIn('delete-me@example.test');
        $this->withToken($first['access_token'])->postJson('/api/v1/me/deletion-request', [
            'confirm' => true,
        ])->assertStatus(202)->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('message', 'Deletion request recorded. Access is restricted. Erasure is not complete.');
        $this->getJson('/api/v1/me/profile')->assertUnauthorized();
        $record = DB::table('orbit_account_deletion_requests')
            ->where('user_id', $first['user']['id'])->first();
        $this->assertSame('pending', $record->status);
        $this->assertNull($record->completed_at);

        // Simulate the token created by a fresh trusted-device OTP re-login.
        $user = \App\Models\OrbitUser::findOrFail($first['user']['id']);
        $device = \App\Models\OrbitDevice::findOrFail($first['device']['id']);
        $new = app(\App\Modules\Identity\Services\TokenService::class)->issue($user, $device, '127.0.0.1');

        $this->withToken($new['access_token'])->getJson('/api/v1/me/profile')
            ->assertStatus(409)->assertJsonPath('code', 'account_deletion_pending');
        $this->getJson('/api/v1/me/deletion-status')->assertOk()
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.can_cancel', true);
        $this->postJson('/api/v1/me/deletion-cancel', [
            'confirm' => true,
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->getJson('/api/v1/me/profile')->assertOk();
        $this->assertNull($user->fresh()->deletion_requested_at);
        $this->assertDatabaseHas('orbit_account_deletion_requests', [
            'user_id' => $user->id, 'status' => 'cancelled',
        ]);
    }


    public function test_deletion_requires_recent_authentication_and_cannot_cancel_after_grace_period(): void
    {
        $tokens = $this->signIn('grace@example.test');
        // A stale session cannot initiate a sensitive deletion operation.
        \App\Models\OrbitSession::whereKey(
            \App\Models\OrbitSession::where('user_id', $tokens['user']['id'])->value('id')
        )->update(['created_at' => now()->subMinutes(11)]);
        $this->withToken($tokens['access_token'])->postJson('/api/v1/me/deletion-request',
            ['confirm' => true])->assertForbidden();
        $this->assertDatabaseCount('orbit_account_deletion_requests', 0);

        \App\Models\OrbitSession::where('user_id', $tokens['user']['id'])
            ->update(['created_at' => now()]);
        $this->postJson('/api/v1/me/deletion-request', ['confirm' => true])
            ->assertStatus(202);
        $user = \App\Models\OrbitUser::findOrFail($tokens['user']['id']);
        $device = \App\Models\OrbitDevice::findOrFail($tokens['device']['id']);
        $again = app(\App\Modules\Identity\Services\TokenService::class)
            ->issue($user, $device, '127.0.0.1');
        DB::table('orbit_account_deletion_requests')->where('user_id', $user->id)
            ->update(['eligible_for_erasure_at' => now()->subMinute()]);
        $this->withToken($again['access_token'])->getJson('/api/v1/me/deletion-status')
            ->assertOk()->assertJsonPath('data.can_cancel', false);
        $this->postJson('/api/v1/me/deletion-cancel', ['confirm' => true])
            ->assertStatus(409);
        $this->assertNotNull($user->fresh()->deletion_requested_at);
        $this->assertDatabaseHas('orbit_account_deletion_requests',
            ['user_id' => $user->id, 'status' => 'pending']);
    }

}
