<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Modules\Config\Services\Totp;
use App\Modules\Moments\Services\MomentLifecycleWorker;
use App\Modules\Moments\Services\MomentNotificationOutboxWorker;
use App\Models\OrbitDevice;
use App\Models\OrbitUser;
use App\Modules\Identity\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OrbitM7MomentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp():void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        config()->set('orbit_media.enabled',true);
        config()->set('orbit_moments.enabled',true);
    }

    private function principal():array
    {
        $user=OrbitUser::create([
            'username'=>'m7_'.Str::random(10),'display_name'=>'M7 local tester','status'=>'active',
        ]);
        $device=OrbitDevice::create([
            'user_id'=>$user->id,'device_public_id'=>(string)Str::uuid(),
            'name'=>'M7 test phone','platform'=>'android',
            'public_key'=>base64_encode(random_bytes(32)),
            'trust_state'=>'trusted','attestation_state'=>'verified','approved_at'=>now(),
        ]);
        return [$user,$device,app(TokenService::class)->issue($user,$device,null)['access_token']];
    }

    private function readyPrivateMedia(OrbitUser $user,OrbitDevice $device):string
    {
        $media=(string)Str::uuid7();$grant=(string)Str::uuid7();
        DB::table('media_objects')->insert([
            'id'=>$media,'owner_user_id'=>$user->id,'purpose'=>'moment','kind'=>'image',
            'declared_mime'=>'image/jpeg','cipher_suite'=>'aes256gcm-v1',
            'object_key'=>'orbit-private/m7/'.Str::uuid(),'state'=>'ready',
            'cipher_bytes'=>122,'cipher_sha256'=>str_repeat('a',64),
            'created_at'=>now()->subDay(),'updated_at'=>now(),'ready_at'=>now(),
        ]);
        DB::table('media_variants')->insert([
            'id'=>(string)Str::uuid7(),'media_id'=>$media,'variant'=>'thumbnail',
            'object_key'=>'orbit-private/m7/'.Str::uuid(),'state'=>'ready',
            'cipher_bytes'=>55,'cipher_sha256'=>str_repeat('b',64),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::table('media_audience_grants')->insert([
            'id'=>$grant,'media_id'=>$media,'issuer_user_id'=>$user->id,
            'recipient_user_id'=>$user->id,'circle_id'=>null,'audience_kind'=>'only_me',
            'policy_version'=>1,'created_at'=>now(),'updated_at'=>now(),
        ]);
        foreach(['original','thumbnail'] as $variant)DB::table('media_device_key_envelopes')->insert([
            'id'=>(string)Str::uuid7(),'media_id'=>$media,'grant_id'=>$grant,
            'recipient_device_id'=>$device->id,'variant'=>$variant,
            'key_version'=>'v1','algorithm'=>'x25519-hkdfsha256-aes256gcm-v1',
            'wrapped_key_ciphertext'=>str_repeat('E',80),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        return $media;
    }

    public function test_new_friend_sync_is_owner_only_and_adds_only_encrypted_active_all_friends_access(): void
    {
        [$owner,$device,$token]=$this->principal();
        [$original,$originalDevice,$originalToken]=$this->principal();
        [$new,$newDevice,$newToken]=$this->principal();
        $makeFriend=function($friend)use($owner){
            $ids=[$owner->id,$friend->id];sort($ids,SORT_STRING);
            DB::table('friendships')->insert(['user_low_id'=>$ids[0],'user_high_id'=>$ids[1],'created_at'=>now()]);
        };
        $makeFriend($original);
        $media=$this->readyPrivateMedia($owner,$device);
        $this->withToken($token)->patchJson('/api/v1/me/preferences/privacy',[
            'moment_default_audience'=>'All Friends',
        ])->assertOk();
        $envelopes=function($recipientDevice){
            return array_map(fn($variant)=>['device_id'=>$recipientDevice->id,'variant'=>$variant,
                'key_version'=>'v1','algorithm'=>'x25519-hkdfsha256-aes256gcm-v1',
                'wrapped_key_ciphertext'=>str_repeat('E',80)],['original','thumbnail']);
        };
        $this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/media/'.$media.'/grants',[
                'audience_kind'=>'accepted_friends','target_ids'=>[],
                'key_envelopes'=>$envelopes($originalDevice),
            ])->assertCreated();
        $id=$this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',[
                'client_id'=>(string)Str::uuid(),'media_id'=>$media,
                'audience_kind'=>'accepted_friends','target_ids'=>[],
            ])->assertCreated()->json('data.moment_id');
        $makeFriend($new);
        // A trusted second owner device without original/thumbnail envelopes
        // must not receive work it cannot complete; the publishing device can.
        $secondOwner=OrbitDevice::create([
            'user_id'=>$owner->id,'device_public_id'=>(string)Str::uuid(),
            'name'=>'Second owner phone','platform'=>'android',
            'public_key'=>base64_encode(random_bytes(32)),
            'trust_state'=>'trusted','attestation_state'=>'verified','approved_at'=>now(),
        ]);
        $secondOwnerToken=app(TokenService::class)->issue($owner,$secondOwner,null)['access_token'];
        $this->withToken($secondOwnerToken)->getJson('/api/v1/me/moments/friend-sync')
            ->assertOk()->assertJsonCount(0,'data.items');
        $this->withToken($token)->getJson('/api/v1/me/moments/friend-sync')
            ->assertOk()->assertJsonPath('data.items.0.recipient_id',$new->id);
        $sync='/api/v1/moments/'.$id.'/friend-sync';
        $body=['recipient_id'=>$new->id,'revision'=>1,'key_envelopes'=>$envelopes($newDevice)];
        $this->withToken($newToken)->getJson('/api/v1/moments/rail')->assertOk()->assertJsonCount(0,'data.items');
        $this->withToken($newToken)->postJson($sync,$body)->assertNotFound();
        $this->withToken($token)->getJson('/api/v1/me/moments/friend-sync')
            ->assertOk()->assertJsonPath('data.items.0.recipient_id',$new->id);
        $this->withToken($token)->postJson($sync,array_replace($body,['revision'=>99]))->assertStatus(409);
        DB::table('blocks')->insert(['blocker_id'=>$new->id,'blocked_id'=>$owner->id,'created_at'=>now()]);
        $this->withToken($token)->getJson('/api/v1/me/moments/friend-sync')->assertOk()->assertJsonCount(0,'data.items');
        $this->withToken($token)->postJson($sync,$body)->assertForbidden();
        DB::table('blocks')->where('blocker_id',$new->id)->where('blocked_id',$owner->id)->delete();
        $this->withToken($token)->patchJson('/api/v1/me/preferences/privacy',['moment_default_audience'=>'Selected People'])->assertOk();
        $this->withToken($token)->getJson('/api/v1/me/moments/friend-sync')->assertOk()->assertJsonCount(0,'data.items');
        $this->withToken($token)->postJson($sync,$body)->assertForbidden();
        $this->withToken($token)->patchJson('/api/v1/me/preferences/privacy',['moment_default_audience'=>'All Friends'])->assertOk();
        $this->withToken($token)->postJson($sync,array_replace($body,['key_envelopes'=>$envelopes($originalDevice)]))->assertStatus(409);
        $this->withToken($token)->postJson($sync,$body)->assertOk()->assertJsonPath('data.added',true);
        $this->withToken($token)->postJson($sync,$body)->assertOk()->assertJsonPath('data.added',false);
        $this->withToken($newToken)->getJson('/api/v1/moments/rail')->assertOk()->assertJsonPath('data.items.0.id',$id);
        $this->withToken($originalToken)->getJson('/api/v1/moments/'.$id)->assertOk();
        $this->withToken($token)->getJson('/api/v1/me/moments/friend-sync')->assertOk()->assertJsonCount(0,'data.items');
        // An existing friend approves a new phone after publication.
        $grant=DB::table('moment_recipients')->where('moment_id',$id)->where('viewer_id',$new->id)->value('authorizing_grant_id');
        $before=DB::table('media_device_key_envelopes')->where('grant_id',$grant)->orderBy('id')->get()->toArray();
        $newPhone=OrbitDevice::create([
            'user_id'=>$new->id,'device_public_id'=>(string)Str::uuid(),
            'name'=>'Second phone','platform'=>'ios','public_key'=>base64_encode(random_bytes(32)),
            'trust_state'=>'pending','attestation_state'=>'verified',
        ]);
        $this->withToken($token)->getJson('/api/v1/me/moments/friend-sync')->assertOk()->assertJsonCount(0,'data.items');
        $newPhone->update(['trust_state'=>'trusted','approved_at'=>now()]);
        $secondToken=app(TokenService::class)->issue($new,$newPhone,null)['access_token'];
        $this->withToken($secondToken)->getJson('/api/v1/moments/'.$id)->assertOk();
        $keyPath='/api/v1/media/'.$media.'/key-envelope?device_id='.$newPhone->id.'&variant=thumbnail';
        $this->withToken($secondToken)->getJson($keyPath)->assertNotFound();
        // Existing recipient repair must work even when audience has no new slots.
        config(['orbit_moments.max_recipients'=>2]);
        $this->withToken($token)->getJson('/api/v1/me/moments/friend-sync')
            ->assertOk()->assertJsonPath('data.items.0.recipient_id',$new->id);
        $repair=array_replace($body,['key_envelopes'=>array_merge($envelopes($newDevice),$envelopes($newPhone))]);
        $this->withToken($token)->postJson($sync,$body)->assertStatus(409);
        $this->withToken($token)->postJson($sync,$repair)->assertOk()->assertJsonPath('data.added',true);
        $this->withToken($secondToken)->getJson($keyPath)->assertOk();
        $this->withToken($secondToken)->getJson(str_replace('thumbnail','original',$keyPath))->assertOk();
        $this->assertSame($grant,DB::table('moment_recipients')->where('moment_id',$id)->where('viewer_id',$new->id)->value('authorizing_grant_id'));
        $this->assertEquals($before,DB::table('media_device_key_envelopes')->where('grant_id',$grant)
            ->where('recipient_device_id',$newDevice->id)->orderBy('id')->get()->toArray());
        $this->assertEquals(1,DB::table('moments')->where('id',$id)->value('audience_revision'));
        $this->withToken($token)->postJson($sync,$repair)->assertOk()->assertJsonPath('data.added',false);
        $this->withToken($token)->getJson('/api/v1/me/moments/friend-sync')->assertOk()->assertJsonCount(0,'data.items');
        // An explicitly revoked envelope must not be resurrected by a sync.
        DB::table('media_device_key_envelopes')->where('grant_id',$grant)->where('recipient_device_id',$newPhone->id)->update(['revoked_at'=>now()]);
        $this->withToken($token)->getJson('/api/v1/me/moments/friend-sync')->assertOk()->assertJsonCount(0,'data.items');
        $this->withToken($token)->postJson($sync,$repair)->assertOk()->assertJsonPath('data.added',false);
        $this->withToken($secondToken)->getJson($keyPath)->assertNotFound();
        DB::table('moments')->where('id',$id)->update(['view_expires_at'=>now()->subSecond()]);
        $this->withToken($token)->postJson($sync,$body)->assertNotFound();
    }

    public function test_selected_friend_new_device_repair_does_not_expand_audience(): void
    {
        [$owner,$device,$token]=$this->principal();
        [$friend,$phone,$friendToken]=$this->principal();
        [$excluded,$excludedPhone,$excludedToken]=$this->principal();
        foreach([$friend,$excluded] as $person){
            $ids=[$owner->id,$person->id];sort($ids,SORT_STRING);
            DB::table('friendships')->insert(['user_low_id'=>$ids[0],'user_high_id'=>$ids[1],'created_at'=>now()]);
        }
        $this->withToken($token)->patchJson('/api/v1/me/preferences/privacy',[
            'moment_default_audience'=>'Selected People'])->assertOk();
        $media=$this->readyPrivateMedia($owner,$device);
        $wrap=fn($d)=>array_map(fn($v)=>['device_id'=>$d->id,'variant'=>$v,
            'key_version'=>'v1','algorithm'=>'x25519-hkdfsha256-aes256gcm-v1',
            'wrapped_key_ciphertext'=>str_repeat('E',80)],['original','thumbnail']);
        $this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/media/'.$media.'/grants',['audience_kind'=>'selected_friends',
                'target_ids'=>[$friend->id],'key_envelopes'=>$wrap($phone)])->assertCreated();
        $id=$this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',['client_id'=>(string)Str::uuid(),'media_id'=>$media,
                'audience_kind'=>'selected_friends','target_ids'=>[$friend->id]])->assertCreated()->json('data.moment_id');
        $new=OrbitDevice::create(['user_id'=>$friend->id,'device_public_id'=>(string)Str::uuid(),
            'name'=>'New Android','platform'=>'android','public_key'=>base64_encode(random_bytes(32)),
            'trust_state'=>'trusted','attestation_state'=>'verified','approved_at'=>now()]);
        $newToken=app(TokenService::class)->issue($friend,$new,null)['access_token'];
        $path='/api/v1/moments/'.$id.'/friend-sync';
        $this->withToken($token)->getJson('/api/v1/me/moments/friend-sync')->assertOk()
            ->assertJsonCount(1,'data.items')->assertJsonPath('data.items.0.recipient_id',$friend->id);
        $this->postJson($path,['recipient_id'=>$excluded->id,'revision'=>1,
            'key_envelopes'=>$wrap($excludedPhone)])->assertForbidden();
        $this->postJson($path,['recipient_id'=>$friend->id,'revision'=>1,
            'key_envelopes'=>array_merge($wrap($phone),$wrap($new))])->assertOk()->assertJsonPath('data.added',true);
        $this->withToken($newToken)->getJson('/api/v1/media/'.$media.'/key-envelope?device_id='.$new->id.'&variant=thumbnail')->assertOk();
        $this->withToken($excludedToken)->getJson('/api/v1/moments/'.$id)->assertNotFound();
        $this->assertEquals(1,DB::table('moment_recipients')->where('moment_id',$id)->where('context_id','friends')->count());
    }

    public function test_backup_rewrap_is_same_account_only_and_never_restores_revoked_moment_access(): void
    {
        [$owner,$phone,$token]=$this->principal();
        [$friend,$source,$friendToken]=$this->principal();
        $ids=[$owner->id,$friend->id];sort($ids,SORT_STRING);
        DB::table('friendships')->insert(['user_low_id'=>$ids[0],'user_high_id'=>$ids[1],'created_at'=>now()]);
        $this->withToken($token)->patchJson('/api/v1/me/preferences/privacy',
            ['moment_default_audience'=>'All Friends'])->assertOk();
        $media=$this->readyPrivateMedia($owner,$phone);
        $wrap=fn($variant)=>json_encode(['v'=>1,'owner'=>$owner->id,'transfer'=>(string)Str::uuid(),
            'purpose'=>'moment','variant'=>$variant,'prefix'=>base64_encode(random_bytes(8)),'length'=>106,
            'ephemeral'=>base64_encode(random_bytes(32)),'salt'=>base64_encode(random_bytes(24)),
            'nonce'=>base64_encode(random_bytes(12)),'data'=>base64_encode(random_bytes(32)),
            'mac'=>base64_encode(random_bytes(16))]);
        $envelopes=array_map(fn($variant)=>['device_id'=>$source->id,'variant'=>$variant,
            'key_version'=>'v1','algorithm'=>'x25519-hkdfsha256-aes256gcm-v1',
            'wrapped_key_ciphertext'=>$wrap($variant)],['original','thumbnail']);
        $this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())->postJson('/api/v1/media/'.$media.'/grants',
            ['audience_kind'=>'accepted_friends','target_ids'=>[],'key_envelopes'=>$envelopes])->assertCreated();
        $moment=$this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())->postJson('/api/v1/moments',
            ['client_id'=>(string)Str::uuid(),'media_id'=>$media,'audience_kind'=>'accepted_friends','target_ids'=>[]])
            ->assertCreated()->json('data.moment_id');
        $path='/api/v1/me/backup';
        $rows=$this->withToken($friendToken)->getJson($path.'/media-keys')->assertOk()->assertJsonCount(2,'data.items')->json('data.items');
        $target=OrbitDevice::create(['user_id'=>$friend->id,'device_public_id'=>(string)Str::uuid(),
            'name'=>'New phone','platform'=>'ios','public_key'=>base64_encode(random_bytes(32)),
            'trust_state'=>'trusted','attestation_state'=>'verified','approved_at'=>now()]);
        $newToken=app(TokenService::class)->issue($friend,$target,null)['access_token'];
        $session=app(TokenService::class)->authenticate($newToken);
        $backup=(string)Str::uuid();$ticket=bin2hex(random_bytes(32));
        DB::table('orbit_backup_challenges')->insert(['id'=>(string)Str::uuid(),'user_id'=>$friend->id,
            'session_id'=>$session->id,'device_id'=>$target->id,'source_device_id'=>$source->id,
            'backup_id'=>$backup,'code_hash'=>str_repeat('a',64),'ticket_hash'=>hash_hmac('sha256','orbit-backup-v1|'.$ticket,(string)config('app.key')),
            'expires_at'=>now()->addMinutes(5),'verified_at'=>now(),'restore_expires_at'=>now()->addMinutes(20),
            'created_at'=>now(),'updated_at'=>now()]);
        $source->update(['trust_state'=>'revoked','revoked_at'=>now()]);
        $items=array_map(function($row){
            $new=json_decode($row['wrapped_key_ciphertext'],true);
            $new['data']=base64_encode(random_bytes(32));
            return ['envelope_id'=>$row['envelope_id'],'wrap'=>json_encode($new)];
        },$rows);
        $body=['backup_id'=>$backup,'restore_ticket'=>$ticket,'items'=>$items];
        $keyPath='/api/v1/media/'.$media.'/key-envelope?device_id='.$target->id.'&variant=thumbnail';
        $this->withToken($newToken)->getJson($keyPath)->assertNotFound();
        $this->withToken($token)->postJson($path.'/restore-media',$body)->assertForbidden();
        $this->withToken($newToken)->postJson($path.'/restore-media',$body)->assertOk()->assertJsonPath('data.accepted',2);
        $this->getJson($keyPath)->assertOk();
        $before=DB::table('media_device_key_envelopes')->where('recipient_device_id',$target->id)->count();
        $this->postJson($path.'/restore-media',$body)->assertOk()->assertJsonPath('data.accepted',2);
        $this->assertSame($before,DB::table('media_device_key_envelopes')->where('recipient_device_id',$target->id)->count());
        DB::table('blocks')->insert(['blocker_id'=>$owner->id,'blocked_id'=>$friend->id,'created_at'=>now()]);
        $this->postJson($path.'/restore-media',$body)->assertOk()->assertJsonPath('data.accepted',0);
        $this->getJson($keyPath)->assertNotFound();
        $this->assertEquals(1,DB::table('moments')->where('id',$moment)->value('audience_revision'));
    }

    public function test_everyone_public_keys_require_consent_and_remain_scoped_to_live_public_media(): void
    {
        [$owner,$device,$token]=$this->principal();
        $private=$this->readyPrivateMedia($owner,$device);
        $media=$this->readyPrivateMedia($owner,$device);
        $keys=[];
        foreach(['original'=>106,'thumbnail'=>39] as $variant=>$length){
            $keys[]=['owner'=>$owner->id,'transfer'=>(string)Str::uuid(),'purpose'=>'moment',
                'variant'=>$variant,'length'=>$length,'key'=>base64_encode(random_bytes(32)),
                'prefix'=>base64_encode(random_bytes(8))];
        }
        $body=['client_id'=>(string)Str::uuid(),'media_id'=>$media,'audience_kind'=>'everyone','target_ids'=>[]];
        config(['orbit_moments.public_enabled'=>false]);
        $this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',array_merge($body,['public_consent'=>true,'public_keys'=>$keys]))->assertForbidden();
        config(['orbit_moments.public_enabled'=>true]);
        $this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',$body)->assertUnprocessable();
        $this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',array_merge($body,['public_consent'=>true,'public_keys'=>$keys,'location_consent'=>true]))->assertUnprocessable();
        $moment=$this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',array_merge($body,['public_consent'=>true,'public_keys'=>$keys]))
            ->assertCreated()->json('data.moment_id');
        [$future,,$futureToken]=$this->principal();
        $service=app(\App\Modules\Moments\Services\PublicMomentKeys::class);
        $record=$service->record($media,$future->id);
        $this->assertNotNull($record);
        $this->assertSame($keys[0]['key'],$service->material($record)['key']);
        $this->assertNotNull($service->record($media,$future->id,'thumbnail'));
        $this->assertNull($service->record($private,$future->id));
        $this->withToken($futureToken)->getJson('/api/v1/moments/'.$moment)->assertOk();
        DB::table('blocks')->insert(['blocker_id'=>$owner->id,'blocked_id'=>$future->id,'reason_code'=>null,'created_at'=>now()]);
        $this->assertNull($service->record($media,$future->id));
        $this->withToken($futureToken)->getJson('/api/v1/moments/'.$moment)->assertNotFound();
        DB::table('blocks')->where('blocker_id',$owner->id)->where('blocked_id',$future->id)->delete();
        config(['orbit_moments.public_enabled'=>false]);
        $this->assertNull($service->record($media,$future->id));
        config(['orbit_moments.public_enabled'=>true]);
        DB::table('moments')->where('id',$moment)->update(['view_expires_at'=>now()->subSecond()]);
        $this->assertNull($service->record($media,$future->id));
    }

    public function test_moderation_evidence_stays_off_until_approved_and_requires_explicit_consent():void
    {
        [$owner,$device,$token]=$this->principal();
        $media=$this->readyPrivateMedia($owner,$device);
        $moment=$this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',[
                'client_id'=>(string)Str::uuid(),'media_id'=>$media,
                'audience_kind'=>'only_me','target_ids'=>[],
            ])->assertCreated()->json('data.moment_id');
        config()->set('orbit_moments.moderation_evidence_enabled',false);
        $this->withToken($token)->getJson('/api/v1/moments/report-evidence-policy')
            ->assertOk()->assertJsonPath('data.voluntary_preview_enabled',false);
        $data=['reason'=>'spam','evidence_consent'=>true,
            'evidence_preview_base64'=>base64_encode("\xFF\xD8".str_repeat('A',30)."\xFF\xD9")];
        $this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments/'.$moment.'/reports',$data)->assertForbidden();
        $this->assertDatabaseCount('moment_reports',0);
        config()->set('orbit_moments.moderation_evidence_enabled',true);
        $this->withToken($token)->getJson('/api/v1/moments/report-evidence-policy')
            ->assertOk()->assertJsonPath('data.voluntary_preview_enabled',true);
        $this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments/'.$moment.'/reports',array_replace($data,[
                'evidence_consent'=>false,
            ]))->assertForbidden();
        $this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments/'.$moment.'/reports',$data)
            ->assertCreated()->assertJsonPath('data.received',true);
        $row=DB::table('moment_reports')->first();
        $this->assertTrue((bool)$row->evidence_consent);
        $this->assertNotSame($data['evidence_preview_base64'],$row->consent_evidence_ciphertext);
    }

    public function test_offline_preview_lease_requires_current_authorization_and_expires_early():void
    {
        [$owner,$device,$token]=$this->principal();
        $media=$this->readyPrivateMedia($owner,$device);
        $id=$this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',[
                'client_id'=>(string)Str::uuid(),'media_id'=>$media,
                'audience_kind'=>'only_me','target_ids'=>[],
            ])->assertCreated()->json('data.moment_id');
        $lease=$this->withToken($token)
            ->getJson('/api/v1/moments/'.$id.'/cache-lease?context_id=self')
            ->assertOk()->assertJsonPath('data.moment_id',$id)
            ->assertJsonPath('data.context_id','self');
        $this->assertLessThanOrEqual(301,\Illuminate\Support\Carbon::parse(
            $lease->json('data.expires_at'))->diffInSeconds(
                \Illuminate\Support\Carbon::parse($lease->json('data.issued_at'))));
        [$stranger,$otherDevice,$otherToken]=$this->principal();
        $this->withToken($otherToken)
            ->getJson('/api/v1/moments/'.$id.'/cache-lease?context_id=self')
            ->assertNotFound();
        DB::table('moments')->where('id',$id)->update([
            'state'=>'deleted','deleted_at'=>now()]);
        $this->withToken($token)
            ->getJson('/api/v1/moments/'.$id.'/cache-lease?context_id=self')
            ->assertNotFound();
    }

    public function test_future_firebase_transport_is_off_and_cannot_register_tokens():void
    {
        [$user,$device,$token]=$this->principal();
        config()->set('orbit_moments.fcm.enabled',false);
        \Illuminate\Support\Facades\Http::fake();
        $this->withToken($token)->getJson('/api/v1/me/moments/push-bootstrap')
            ->assertOk()->assertJsonPath('data.enabled',false);
        $this->withToken($token)->postJson('/api/v1/me/moments/push-token',[
            'token'=>str_repeat('T',50),'platform'=>'android',
        ])->assertNotFound();
        $this->assertDatabaseCount('moment_push_devices',0);
        $this->assertFalse(app(\App\Modules\Moments\Services\MomentFcmTransport::class)->enabled());
        $stats=app(\App\Modules\Moments\Services\MomentPushDeliveryWorker::class)->run(5);
        $this->assertSame(0,$stats['attempted']);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_future_fcm_bootstrap_requires_both_push_preferences():void
    {
        [$user,$device,$token]=$this->principal();
        config()->set('orbit_moments.fcm.enabled',true);
        config()->set('orbit_moments.fcm.project_id','orbit-development');
        config()->set('orbit_moments.fcm.api_key','test-not-secret');
        config()->set('orbit_moments.fcm.sender_id','1234567890');
        config()->set('orbit_moments.fcm.android_app_id','android-app');
        config()->set('orbit_moments.fcm.ios_app_id','ios-app');
        config()->set('orbit_moments.fcm.ios_bundle_id','com.example.orbit');
        $this->withToken($token)->getJson('/api/v1/me/moments/push-bootstrap')
            ->assertOk()->assertJsonPath('data.enabled',false);
        $this->withToken($token)->patchJson('/api/v1/me/preferences/notifications',[
            'moments_notifications_enabled'=>true,
        ])->assertOk();
        $this->withToken($token)->getJson('/api/v1/me/moments/push-bootstrap')
            ->assertOk()->assertJsonPath('data.enabled',false);
        $this->withToken($token)->patchJson('/api/v1/me/preferences/notifications',[
            'push_notifications_enabled'=>true,
        ])->assertOk();
        // Client settings alone must NOT initialize Firebase before the
        // service-account file has been supplied outside the web root.
        $this->withToken($token)->getJson('/api/v1/me/moments/push-bootstrap')
            ->assertOk()->assertJsonPath('data.enabled',false);

        $key=openssl_pkey_new([
            'private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048,
        ]);
        $this->assertNotFalse($key);
        $this->assertTrue(openssl_pkey_export($key,$privateKey));
        $file=tempnam(sys_get_temp_dir(),'orbit-m7-test-fcm-');
        $this->assertNotFalse($file);
        file_put_contents($file,json_encode([
            'type'=>'service_account','project_id'=>'orbit-development',
            'client_email'=>'test-fcm@orbit-development.iam.gserviceaccount.com',
            'private_key'=>$privateKey,
        ],JSON_THROW_ON_ERROR));
        config()->set('orbit_moments.fcm.service_account_path',$file);
        try {
            $this->withToken($token)->getJson('/api/v1/me/moments/push-bootstrap')
                ->assertOk()->assertJsonPath('data.enabled',true);
        } finally {
            @unlink($file);
        }
    }

    public function test_account_erasure_purges_encrypted_fcm_tokens_before_identity_deletion():void
    {
        [$owner,$device]=$this->principal();
        DB::table('moment_push_devices')->insert([
            'device_id'=>$device->id,'user_id'=>$owner->id,
            'token_ciphertext'=>\Illuminate\Support\Facades\Crypt::encryptString(
                str_repeat('t',50)),
            'token_digest'=>hash('sha256',str_repeat('t',50)),
            'platform'=>'android','created_at'=>now(),'updated_at'=>now(),
        ]);
        $this->assertDatabaseCount('moment_push_devices',1);
        app(\App\Modules\Moments\Services\MomentErasureService::class)
            ->eraseUser($owner->id);
        $this->assertDatabaseCount('moment_push_devices',0);
    }

    public function test_flag_closed_denies_moments_even_with_valid_token():void
    {
        [$user,$device,$token]=$this->principal();
        config()->set('orbit_moments.enabled',false);
        $this->withToken($token)->getJson('/api/v1/moments')->assertNotFound();
        $this->assertDatabaseCount('moments',0);
    }

    public function test_private_publish_is_real_idempotent_and_not_visible_to_strangers():void
    {
        [$owner,$device,$token]=$this->principal();
        $media=$this->readyPrivateMedia($owner,$device);
        $payload=['client_id'=>(string)Str::uuid(),'media_id'=>$media,
            'audience_kind'=>'only_me','target_ids'=>[]];
        $key=(string)Str::uuid();
        $post=$this->withToken($token)->withHeader('Idempotency-Key',$key)
            ->postJson('/api/v1/moments',$payload)->assertCreated()
            ->assertJsonPath('data.published',true)
            ->assertJsonPath('data.audience_keys_confirmed',true);
        $id=$post->json('data.moment_id');
        $this->assertTrue(Str::isUuid($id));
        $this->withToken($token)->withHeader('Idempotency-Key',$key)
            ->postJson('/api/v1/moments',$payload)->assertOk()->assertJsonPath('data.moment_id',$id);
        $this->assertDatabaseCount('moments',1);
        $this->withToken($token)->getJson('/api/v1/moments/'.$id)->assertOk()->assertJsonPath('data.media_id',$media);
        [$stranger,$theirDevice,$theirToken]=$this->principal();
        $this->withToken($theirToken)->getJson('/api/v1/moments/'.$id)->assertNotFound();
        $this->withToken($theirToken)->postJson('/api/v1/moments/'.$id.'/views')->assertNotFound();
        $this->withToken($theirToken)->getJson('/api/v1/moments/'.$id.'/comments')->assertNotFound();
        $this->withToken($theirToken)->getJson('/api/v1/moments/'.$id.'/media-manifest')->assertNotFound();
        $this->withToken($token)->putJson('/api/v1/moments/'.$id.'/reaction',['reaction_code'=>'love'])
            ->assertOk()->assertJsonPath('data.my_reaction','love');
        $this->withToken($token)->getJson('/api/v1/moments/'.$id)
            ->assertOk()->assertJsonPath('data.my_reaction','love');
        $this->withToken($token)->postJson('/api/v1/moments/'.$id.'/views')->assertNoContent();
        $this->assertDatabaseCount('moment_views',0);
        $this->withToken($token)->patchJson('/api/v1/me/preferences/privacy',[
            'read_receipts_enabled'=>true,
        ])->assertOk();
        $this->withToken($token)->postJson('/api/v1/moments/'.$id.'/views')->assertNoContent();
        $this->assertDatabaseCount('moment_views',1);
    }

    public function test_owner_caption_edit_and_audience_retry_require_versions():void
    {
        [$owner,$device,$token]=$this->principal();
        $media=$this->readyPrivateMedia($owner,$device);
        $id=$this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',[
                'client_id'=>(string)Str::uuid(),'media_id'=>$media,
                'audience_kind'=>'only_me','target_ids'=>[],
            ])->assertCreated()->json('data.moment_id');
        $this->withToken($token)->patchJson('/api/v1/moments/'.$id,[
            'revision'=>1,'caption_ciphertext'=>str_repeat('C',64),
            'caption_key_version'=>'v1',
        ])->assertOk()->assertJsonPath('data.publish_version',2);
        $this->withToken($token)->patchJson('/api/v1/moments/'.$id,[
            'revision'=>1,'caption_ciphertext'=>str_repeat('C',64),
            'caption_key_version'=>'v1',
        ])->assertStatus(409);
        $payload=['audience_kind'=>'only_me','target_ids'=>[],'revision'=>1];
        $this->withToken($token)->postJson('/api/v1/moments/'.$id.'/audience',
            $payload)->assertOk()->assertJsonPath('data.audience_revision',2);
        $this->withToken($token)->postJson('/api/v1/moments/'.$id.'/audience',
            $payload)->assertOk()->assertJsonPath('data.replayed',true);
        $this->withToken($token)->patchJson('/api/v1/moments/'.$id,[
            'revision'=>2,'tagged_user_ids'=>[],
        ])->assertOk()->assertJsonPath('data.publish_version',3);
        $this->withToken($token)->getJson('/api/v1/moments/'.$id)
            ->assertOk()->assertJsonPath('data.audience_kind','only_me')
            ->assertJsonPath('data.publish_version',3)
            ->assertJsonPath('data.caption_ciphertext',str_repeat('C',64));
    }

    public function test_private_moment_notices_are_opt_in_and_do_not_consume_transport_outbox():void
    {
        [$owner,$device,$token]=$this->principal();
        $media=$this->readyPrivateMedia($owner,$device);
        $moment=$this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',[
                'client_id'=>(string)Str::uuid(),'media_id'=>$media,
                'audience_kind'=>'only_me','target_ids'=>[],
            ])->assertCreated()->json('data.moment_id');
        $this->withToken($token)->getJson('/api/v1/me/moments/notifications')
            ->assertOk()->assertJsonPath('data.items',[]);
        $stats=app(MomentNotificationOutboxWorker::class)->run(10);
        $this->assertSame(1,$stats['processed']);
        $this->assertDatabaseCount('moment_notification_inbox',0);
        $this->assertDatabaseCount('moment_notification_projected_events',1);
        $this->assertDatabaseHas('moment_events_outbox',[
            'moment_id'=>$moment,'status'=>'pending',
        ]);
        $this->assertSame(0,app(MomentNotificationOutboxWorker::class)->run(10)['processed']);
        $this->withToken($token)->postJson(
            '/api/v1/me/moments/notifications/'.(string)Str::uuid().'/read')
            ->assertNotFound();
    }

    public function test_unauthorized_grants_never_create_a_moment():void
    {
        [$user,$device,$token]=$this->principal();
        $media=$this->readyPrivateMedia($user,$device);
        $this->withToken($token)->patchJson('/api/v1/me/preferences/privacy',[
            'moment_default_audience'=>'Selected People',
        ])->assertOk();
        $this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',[
                'client_id'=>(string)Str::uuid(),'media_id'=>$media,
                'audience_kind'=>'selected_friends','target_ids'=>[(string)Str::uuid()],
            ])->assertStatus(422);
        $this->assertDatabaseCount('moments',0);
    }
    public function test_m7_reads_expire_at_seven_days_from_publication_not_upload():void
    {
        [$owner,$device,$token]=$this->principal();
        $media=$this->readyPrivateMedia($owner,$device);
        $res=$this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',[
                'client_id'=>(string)Str::uuid(),'media_id'=>$media,
                'audience_kind'=>'only_me','target_ids'=>[],
            ])->assertCreated();
        $id=$res->json('data.moment_id');
        $this->travel(6)->days();
        $this->withToken($token)->getJson('/api/v1/moments/'.$id)->assertOk();
        $this->travel(2)->days();
        $this->withToken($token)->getJson('/api/v1/moments/'.$id)->assertNotFound();
        $this->assertSame(1,app(MomentLifecycleWorker::class)->run()['expired']);
        $this->assertDatabaseHas('moments',['id'=>$id,'state'=>'expired']);
        $this->travel(23)->days();
        $this->assertSame(1,app(MomentLifecycleWorker::class)->run()['queued_purges']);
        $this->assertDatabaseHas('media_delete_jobs',['media_id'=>$media,'reason'=>'moment_retention']);
    }

    public function test_engagement_counts_are_authorized_and_exclude_deleted_interactions():void
    {
        [$owner,$device,$token]=$this->principal();
        $media=$this->readyPrivateMedia($owner,$device);
        $id=$this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',[
                'client_id'=>(string)Str::uuid(),'media_id'=>$media,
                'audience_kind'=>'only_me','target_ids'=>[],
            ])->assertCreated()->json('data.moment_id');
        $path='/api/v1/moments/'.$id;
        $this->withToken($token)->getJson($path)->assertOk()
            ->assertJsonPath('data.like_count',0)->assertJsonPath('data.comment_count',0);
        $this->withToken($token)->putJson($path.'/reaction',['context_id'=>'self','reaction_code'=>'like'])->assertOk();
        $comment=$this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson($path.'/comments',['context_id'=>'self','body_ciphertext'=>str_repeat('C',80),'key_version'=>'v1'])
            ->assertCreated()->json('data.comment_id');
        $this->withToken($token)->getJson($path)->assertOk()
            ->assertJsonPath('data.engagement_context_id','self')
            ->assertJsonPath('data.like_count',1)->assertJsonPath('data.comment_count',1);
        [,,$stranger]=$this->principal();
        $this->withToken($stranger)->getJson($path)->assertNotFound();
        $this->withToken($token)->deleteJson($path.'/reaction',['context_id'=>'self'])->assertNoContent();
        $this->withToken($token)->deleteJson($path.'/comments/'.$comment,['context_id'=>'self'])->assertNoContent();
        $this->withToken($token)->getJson($path)->assertOk()
            ->assertJsonPath('data.like_count',0)->assertJsonPath('data.comment_count',0);
    }

    public function test_comment_replay_and_report_never_expose_plaintext():void
    {
        [$owner,$device,$token]=$this->principal();
        $media=$this->readyPrivateMedia($owner,$device);
        $id=$this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',[
                'client_id'=>(string)Str::uuid(),'media_id'=>$media,
                'audience_kind'=>'only_me','target_ids'=>[],
            ])->assertCreated()->json('data.moment_id');
        $key=(string)Str::uuid();
        $payload=['body_ciphertext'=>str_repeat('C',80),'key_version'=>'v1'];
        $first=$this->withToken($token)->withHeader('Idempotency-Key',$key)
            ->postJson('/api/v1/moments/'.$id.'/comments',$payload)->assertCreated();
        $cid=$first->json('data.comment_id');
        $this->withToken($token)->withHeader('Idempotency-Key',$key)
            ->postJson('/api/v1/moments/'.$id.'/comments',$payload)
            ->assertOk()->assertJsonPath('data.comment_id',$cid);
        $this->assertDatabaseCount('moment_comments',1);
        $this->withToken($token)->getJson('/api/v1/moments/'.$id.'/comments')
            ->assertOk()->assertJsonCount(1,'data.items');
        $this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments/'.$id.'/reports',[
            'reason'=>'privacy','evidence_consent'=>false,
        ])->assertCreated();
        $this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments/'.$id.'/reports',[
            'reason'=>'privacy','evidence_consent'=>false,
            'consent_evidence_ciphertext'=>str_repeat('X',64),
        ])->assertUnprocessable();
    }

    public function test_global_nobody_setting_blocks_friend_publication_even_with_grants():void
    {
        [$owner,$device,$token]=$this->principal();
        $media=$this->readyPrivateMedia($owner,$device);
        [$friend,$friendDevice,$friendToken]=$this->principal();
        [$lo,$hi]=app(\App\Modules\Social\Services\SocialGraphService::class)->canonical($owner->id,$friend->id);
        DB::table('friendships')->insert(['user_low_id'=>$lo,'user_high_id'=>$hi,'created_at'=>now()]);
        $grant=(string)Str::uuid7();
        DB::table('media_audience_grants')->insert([
            'id'=>$grant,'media_id'=>$media,'issuer_user_id'=>$owner->id,'recipient_user_id'=>$friend->id,
            'audience_kind'=>'selected_friends','policy_version'=>2,'created_at'=>now(),'updated_at'=>now(),
        ]);
        foreach(['original','thumbnail'] as $v)DB::table('media_device_key_envelopes')->insert([
            'id'=>(string)Str::uuid7(),'media_id'=>$media,'grant_id'=>$grant,
            'recipient_device_id'=>$friendDevice->id,'variant'=>$v,'key_version'=>'v1',
            'algorithm'=>'x25519-hkdfsha256-aes256gcm-v1',
            'wrapped_key_ciphertext'=>str_repeat('W',80),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $request=['client_id'=>(string)Str::uuid(),'media_id'=>$media,
            'audience_kind'=>'selected_friends','target_ids'=>[$friend->id]];
        $key=(string)Str::uuid();
        $this->withToken($token)->withHeader('Idempotency-Key',$key)
            ->postJson('/api/v1/moments',$request)->assertForbidden();
        $this->withToken($token)->patchJson('/api/v1/me/preferences/privacy',[
            'moment_default_audience'=>'Selected People',
        ])->assertOk();
        // Grant envelopes can be staged before M7 publication, but never
        // reveal any ciphertext until the server commits a live Moment.
        $this->withToken($friendToken)->getJson('/api/v1/media/'.$media)->assertNotFound();
        $id=$this->withToken($token)->withHeader('Idempotency-Key',$key)
            ->postJson('/api/v1/moments',$request)->assertCreated()->json('data.moment_id');
        $this->withToken($friendToken)->getJson('/api/v1/media/'.$media)->assertOk();
        // An M6 key grant alone cannot bypass the M7 audience revision.
        DB::table('moment_recipients')->where('moment_id',$id)
            ->where('viewer_id',$friend->id)->update(['revoked_at'=>now()]);
        $this->withToken($friendToken)->getJson('/api/v1/media/'.$media)->assertNotFound();
        $this->withToken($friendToken)->getJson('/api/v1/moments/'.$id)->assertNotFound();
        $this->withToken($token)->patchJson('/api/v1/me/preferences/privacy',[
            'moment_default_audience'=>'Nobody',
        ])->assertOk();
        $this->withToken($friendToken)->getJson('/api/v1/moments/'.$id)->assertNotFound();
    }

    public function test_admin_reuses_layout_and_is_permission_gated():void
    {
        $role=AdminRole::create(['name'=>'M7 auditor','permissions'=>['moments.read']]);
        $admin=AdminUser::create([
            'name'=>'M7 Auditor','email'=>'m7-auditor@example.test','status'=>'active',
            'password'=>'Secure-Password!123','totp_secret'=>(new Totp())->generateSecret(),
        ]);
        $admin->roles()->attach($role->id);
        $this->be($admin,'admin');
        $this->get('/admin/moments')->assertOk()->assertSee('Moment Management')
            ->assertDontSee('wrapped_key_ciphertext')->assertDontSee('body_ciphertext');
        $role->update(['permissions'=>['users.read']]);
        $this->get('/admin/moments')->assertForbidden();
    }

    public function test_interrupted_prep_reclaims_only_orphan_recipient_keys_not_private_owner_keys():void
    {
        [$owner,$device,$token]=$this->principal();
        [$friend,$friendDevice,$friendToken]=$this->principal();
        $media=$this->readyPrivateMedia($owner,$device);
        DB::table('media_objects')->where('id',$media)
            ->update(['created_at'=>now()->subHours(4)]);
        $orphan=(string)Str::uuid7();
        DB::table('media_audience_grants')->insert([
            'id'=>$orphan,'media_id'=>$media,'issuer_user_id'=>$owner->id,
            'recipient_user_id'=>$friend->id,'circle_id'=>null,
            'audience_kind'=>'selected_friends','policy_version'=>2,
            'created_at'=>now()->subHours(3),'updated_at'=>now()->subHours(3),
        ]);
        $stats=app(MomentLifecycleWorker::class)->run();
        $this->assertSame(1,$stats['orphan_grants_revoked']);
        $this->assertNotNull(DB::table('media_audience_grants')
            ->where('id',$orphan)->value('revoked_at'));
        $this->assertDatabaseHas('media_audience_grants',[
            'media_id'=>$media,'recipient_user_id'=>$owner->id,
            'audience_kind'=>'only_me','revoked_at'=>null,
        ]);
    }

    public function test_voice_moment_requires_verified_independently_encrypted_waveform():void
    {
        [$owner,$device,$token]=$this->principal();
        $media=$this->readyPrivateMedia($owner,$device);
        DB::table('media_objects')->where('id',$media)->update([
            'kind'=>'audio','declared_mime'=>'audio/mp4',
            'declared_duration_ms'=>45000,
        ]);
        // The image derivative is not valid for an audio Moment.
        $withoutWave=['client_id'=>(string)Str::uuid(),'media_id'=>$media,
            'audience_kind'=>'only_me','target_ids'=>[]];
        $this->withToken($token)
            ->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',$withoutWave)->assertStatus(409);
        DB::table('media_variants')->where('media_id',$media)
            ->where('variant','thumbnail')->update(['variant'=>'waveform']);
        DB::table('media_device_key_envelopes')->where('media_id',$media)
            ->where('variant','thumbnail')->update(['variant'=>'waveform']);
        $client=(string)Str::uuid();
        $payload=['client_id'=>$client,'media_id'=>$media,
            'audience_kind'=>'only_me','target_ids'=>[]];
        $id=$this->withToken($token)
            ->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',$payload)->assertCreated()
            ->assertJsonPath('data.published',true)->json('data.moment_id');
        $this->withToken($token)->getJson('/api/v1/moments/'.$id)
            ->assertOk()->assertJsonPath('data.media_kind','audio')
            ->assertJsonPath('data.duration_ms',45000);
        $this->withToken($token)->getJson('/api/v1/moments/receipt/'.$client)
            ->assertOk()->assertJsonPath('data.moment_id',$id)
            ->assertJsonPath('data.audience_keys_confirmed',true);
        [$other,$otherDevice,$theirToken]=$this->principal();
        $this->withToken($theirToken)->getJson('/api/v1/moments/receipt/'.$client)
            ->assertNotFound();
        $this->withToken($theirToken)->getJson('/api/v1/moments/'.$id)
            ->assertNotFound();
    }

    public function test_place_metadata_is_private_ciphertext_and_requires_explicit_consent():void
    {
        [$owner,$device,$token]=$this->principal();
        $media=$this->readyPrivateMedia($owner,$device);
        $body=['client_id'=>(string)Str::uuid(),'media_id'=>$media,
            'audience_kind'=>'only_me','target_ids'=>[],
            'place_ciphertext'=>str_repeat('Q',80),
            'place_key_version'=>'v1'];
        $this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',$body)->assertUnprocessable();
        $body['location_consent']=true;
        $id=$this->withToken($token)
            ->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',$body)->assertCreated()
            ->json('data.moment_id');
        $this->withToken($token)->getJson('/api/v1/moments/'.$id)
            ->assertOk()->assertJsonPath('data.place_ciphertext',str_repeat('Q',80))
            ->assertJsonPath('data.tagged_user_ids',[]);
        [$stranger,$otherDevice,$otherToken]=$this->principal();
        $this->withToken($otherToken)->getJson('/api/v1/moments/'.$id)->assertNotFound();
        $this->assertDatabaseHas('moments',['id'=>$id,'location_consent'=>true]);
    }

    public function test_moment_rejects_tagging_unrelated_people():void
    {
        [$owner,$device,$token]=$this->principal();
        [$other]=$this->principal();
        $media=$this->readyPrivateMedia($owner,$device);
        $payload=['client_id'=>(string)Str::uuid(),'media_id'=>$media,
            'audience_kind'=>'only_me','target_ids'=>[],
            'tagged_user_ids'=>[$other->id]];
        $this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',$payload)->assertUnprocessable();
        $this->assertDatabaseCount('moment_people_tags',0);
    }

    public function test_encrypted_comment_cursor_does_not_skip_same_second_replies():void
    {
        [$owner,$device,$token]=$this->principal();
        $media=$this->readyPrivateMedia($owner,$device);
        $moment=$this->withToken($token)
            ->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',[
                'client_id'=>(string)Str::uuid(),'media_id'=>$media,
                'audience_kind'=>'only_me','target_ids'=>[],
            ])->assertCreated()->json('data.moment_id');
        for($i=0;$i<3;$i++){
            $this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
                ->postJson('/api/v1/moments/'.$moment.'/comments',[
                    'context_id'=>'self','body_ciphertext'=>str_repeat((string)($i+1),64),
                    'key_version'=>'v1',
                ])->assertCreated();
        }
        // Regression: multiple encrypted replies can share one timestamp.
        $sameSecond=now()->startOfSecond();
        DB::table('moment_comments')->where('moment_id',$moment)
            ->update(['created_at'=>$sameSecond]);
        $first=$this->withToken($token)->getJson(
            '/api/v1/moments/'.$moment.'/comments?context_id=self&limit=2')
            ->assertOk()->json('data');
        $this->assertCount(2,$first['items']);
        $this->assertNotNull($first['next_before_id']);
        $second=$this->withToken($token)->getJson(
            '/api/v1/moments/'.$moment.'/comments?' . http_build_query([
                'context_id'=>'self','limit'=>2,
                'before'=>$first['next_before'],
                'before_id'=>$first['next_before_id'],
            ]))->assertOk()->json('data');
        $this->assertCount(1,$second['items']);
        $ids=array_merge(array_column($first['items'],'id'),
            array_column($second['items'],'id'));
        $this->assertCount(3,array_unique($ids));
    }

    public function test_owner_cannot_use_account_report_to_target_themself():void
    {
        [$owner,$device,$token]=$this->principal();
        $media=$this->readyPrivateMedia($owner,$device);
        $id=$this->withToken($token)->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments',[
                'client_id'=>(string)Str::uuid(),'media_id'=>$media,
                'audience_kind'=>'only_me','target_ids'=>[],
            ])->assertCreated()->json('data.moment_id');
        $this->withToken($token)
            ->withHeader('Idempotency-Key',(string)Str::uuid())
            ->postJson('/api/v1/moments/'.$id.'/reports',[
                'context_id'=>'self','reason'=>'spam',
                'evidence_consent'=>false,'report_target'=>'account',
            ])->assertUnprocessable();
        $this->assertDatabaseCount('moment_reports',0);
    }

}
