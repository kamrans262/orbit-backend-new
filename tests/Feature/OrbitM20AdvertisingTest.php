<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\OrbitDevice;
use App\Models\OrbitUser;
use App\Modules\Identity\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OrbitM20AdvertisingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        config([
            'orbit_advertising.enabled'=>true,
            'orbit_advertising.retention_approved'=>true,
            'orbit_advertising.age_protection_approved'=>true,
            'orbit_advertising.viewability_approved'=>true,
            'orbit_advertising.privacy_approved'=>true,
            'orbit_advertising.minimum_visible_ms'=>1000,
        ]);
        Storage::fake('local');
    }

    private function member(): array
    {
        $user=OrbitUser::create([
            'username'=>'sponsor_'.Str::random(12),
            'display_name'=>'Private Orbit member','status'=>'active',
        ]);
        $device=OrbitDevice::create([
            'user_id'=>$user->id,'device_public_id'=>(string)Str::uuid(),
            'name'=>'M20 device','platform'=>'android',
            'public_key'=>base64_encode(random_bytes(32)),
            'trust_state'=>'trusted','attestation_state'=>'verified','approved_at'=>now(),
        ]);
        $token=app(TokenService::class)->issue($user,$device,null)['access_token'];
        return [$user,$device,$token];
    }

    private function admin(array $permissions, ?string $roleName=null): AdminUser
    {
        $role=AdminRole::create([
            'name'=>$roleName??('M20 role '.Str::uuid()),'permissions'=>$permissions,
        ]);
        $admin=AdminUser::create([
            'name'=>'Advertising operator',
            'email'=>Str::uuid().'@example.test',
            'password'=>'StrongTestPassword123!',
            'totp_secret'=>(new \App\Modules\Config\Services\Totp())->generateSecret(),
            'status'=>'active',
        ]);
        $admin->roles()->attach($role->id);
        return $admin;
    }

    private function creativeReady(string $owner=''): array
    {
        $admin=$this->admin(['advertising.read','advertising.manage']);
        $sponsor=(string)Str::uuid();
        $creative=(string)Str::uuid();
        $campaign=(string)Str::uuid();
        DB::table('ad_sponsors')->insert([
            'id'=>$sponsor,'display_name'=>'Example sponsor','legal_name'=>'Example LLC',
            'approved_domain'=>'example.com','status'=>'verified',
            'verification_status'=>'verified','created_by'=>$admin->id,
            'verified_by'=>$admin->id,'verified_at'=>now(),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        Storage::disk('local')->put('advertising/creatives/example.png','test-png-bytes');
        DB::table('ad_creatives')->insert([
            'id'=>$creative,'sponsor_id'=>$sponsor,'revision'=>1,
            'title'=>'Verified promotion','subtitle'=>'Safe supporting text',
            'private_path'=>'advertising/creatives/example.png',
            'sha256'=>str_repeat('a',64),'mime'=>'image/png',
            'width'=>600,'height'=>200,'cta_url'=>'https://example.com/product',
            'status'=>'approved','submitted_by'=>$admin->id,
            'reviewed_by'=>$admin->id,'reviewed_at'=>now(),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::table('ad_campaigns')->insert([
            'id'=>$campaign,'sponsor_id'=>$sponsor,'creative_id'=>$creative,
            'name'=>'Demo campaign','creative_revision'=>1,'revision'=>3,
            'status'=>'active','starts_at'=>now()->subHour(),
            'ends_at'=>now()->addDay(),'priority'=>5,
            'created_by'=>$admin->id,
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::table('ad_campaign_placements')->insert([
            'campaign_id'=>$campaign,'placement_key'=>'home.promo','created_at'=>now(),
        ]);
        DB::table('ad_placements')->where('key','home.promo')->update([
            'enabled'=>true,'daily_decision_cap'=>2,'daily_impression_cap'=>2,
        ]);
        return [$sponsor,$creative,$campaign];
    }

    public function test_erasure_purges_only_member_ad_state_and_reconciles_metrics(): void
    {
        $this->creativeReady();
        [$first,$d1,$token1]=$this->member();
        [$other,$d2,$token2]=$this->member();
        $one=$this->withToken($token1)->postJson('/api/v1/ads/decisions',[
            'placement'=>'home.promo','request_id'=>(string)Str::uuid(),
        ])->assertOk()->json('data');
        $two=$this->withToken($token2)->postJson('/api/v1/ads/decisions',[
            'placement'=>'home.promo','request_id'=>(string)Str::uuid(),
        ])->assertOk()->json('data');
        foreach ([[$one,$token1],[$two,$token2]] as [$d,$token]) {
            $this->withToken($token)->postJson('/api/v1/ads/measurements',[
                'decision_id'=>$d['decision_id'],'event_type'=>'impression',
                'client_event_id'=>(string)Str::uuid(),
                'measurement_token'=>$d['measurement_token'],
                'evidence'=>['visible_duration_ms'=>1600],
            ])->assertOk();
        }
        $this->assertDatabaseCount('ad_decisions',2);
        $this->assertSame(2,(int)DB::table('ad_daily_aggregates')->sum('impressions'));
        $counts=app(\App\Modules\Advertising\Services\AdvertisingErasureService::class)
            ->eraseViewer($first->id);
        $this->assertSame(['decisions'=>1,'measurement_events'=>1,
            'frequency_windows'=>1],$counts);
        $this->assertDatabaseCount('ad_decisions',1);
        $this->assertDatabaseCount('ad_measurement_events',1);
        $this->assertDatabaseCount('ad_frequency_windows',1);
        $this->assertSame(1,(int)DB::table('ad_daily_aggregates')->sum('impressions'));
        $this->assertDatabaseHas('ad_decisions',['id'=>$two['decision_id']]);
        $this->assertDatabaseMissing('ad_decisions',['id'=>$one['decision_id']]);
        $this->assertSame(['decisions'=>0,'measurement_events'=>0,
            'frequency_windows'=>0],app(\App\Modules\Advertising\Services\AdvertisingErasureService::class)
                ->eraseViewer($first->id));
    }

    public function test_disabled_by_default_and_trusted_capabilities_are_data_free(): void
    {
        $this->getJson('/api/v1/ads/capabilities')->assertUnauthorized();
        [$user,$device,$token]=$this->member();
        config(['orbit_advertising.enabled'=>false]);
        $this->withToken($token)->getJson('/api/v1/ads/capabilities')
            ->assertOk()->assertJsonPath('data.available',false)
            ; // Dot-containing placement keys are literal map keys.
        $this->assertFalse($this->withToken($token)
            ->getJson('/api/v1/ads/capabilities')->json('data.placements')['home.promo']);
        $this->withToken($token)->postJson('/api/v1/ads/decisions',[
            'placement'=>'home.promo','request_id'=>(string)Str::uuid(),
        ])->assertStatus(503);
        config(['orbit_advertising.enabled'=>true,
            'orbit_advertising.viewability_approved'=>false]);
        $this->withToken($token)->getJson('/api/v1/ads/capabilities')
            ->assertJsonPath('data.available',false);
        config(['orbit_advertising.viewability_approved'=>true]);
        $device->update(['trust_state'=>'pending']);
        $this->withToken($token)->getJson('/api/v1/ads/capabilities')->assertForbidden();
    }

    public function test_no_placements_are_enabled_at_migration_and_no_unapproved_surface(): void
    {
        [$user,$device,$token]=$this->member();
        $this->assertDatabaseHas('ad_placements',['key'=>'home.promo','enabled'=>0]);
        $this->assertDatabaseHas('ad_placements',['key'=>'moments.promo','enabled'=>0]);
        $this->withToken($token)->postJson('/api/v1/ads/decisions',[
            'placement'=>'home.promo','request_id'=>(string)Str::uuid(),
        ])->assertOk()->assertExactJson(['data'=>null]);
        $this->withToken($token)->postJson('/api/v1/ads/decisions',[
            'placement'=>'sos.alert','request_id'=>(string)Str::uuid(),
        ])->assertUnprocessable();
        $this->assertDatabaseCount('ad_decisions',0);
    }

    public function test_real_decision_is_not_an_impression_and_measurement_is_idempotent(): void
    {
        [$sponsor,$creative,$campaign]=$this->creativeReady();
        [$user,$device,$token]=$this->member();
        $requestId=(string)Str::uuid();
        $payload=['placement'=>'home.promo','request_id'=>$requestId];
        $response=$this->withToken($token)->postJson('/api/v1/ads/decisions',$payload)
            ->assertOk()->assertJsonPath('data.creative.disclosure','Sponsored');
        $item=$response->json('data');
        $this->assertSame('https://example.com/product',$item['cta']['destination_url']);
        $response->assertDontSee($user->id)->assertDontSee('recipient_user_id')
            ->assertDontSee('location');
        $this->assertDatabaseCount('ad_decisions',1);
        $this->assertDatabaseCount('ad_measurement_events',0);
        $this->withToken($token)->postJson('/api/v1/ads/decisions',$payload)
            ->assertJsonPath('data.decision_id',$item['decision_id']);
        $this->assertDatabaseCount('ad_decisions',1);
        $event=[
            'decision_id'=>$item['decision_id'],
            'event_type'=>'impression','client_event_id'=>(string)Str::uuid(),
            'measurement_token'=>$item['measurement_token'],
            'evidence'=>['visible_duration_ms'=>200],
        ];
        $this->withToken($token)->postJson('/api/v1/ads/measurements',$event)
            ->assertUnprocessable();
        $event['evidence']['visible_duration_ms']=1500;
        $this->withToken($token)->postJson('/api/v1/ads/measurements',$event)
            ->assertJsonPath('data.accepted',true)->assertJsonPath('data.deduplicated',false);
        $this->withToken($token)->postJson('/api/v1/ads/measurements',$event)
            ->assertJsonPath('data.deduplicated',true);
        $event['client_event_id']=(string)Str::uuid();
        $this->withToken($token)->postJson('/api/v1/ads/measurements',$event)
            ->assertJsonPath('data.deduplicated',true);
        $event['event_type']='click';
        $event['client_event_id']=(string)Str::uuid();
        $this->withToken($token)->postJson('/api/v1/ads/measurements',$event)
            ->assertJsonPath('data.accepted',true);
        $this->assertDatabaseHas('ad_daily_aggregates',[
            'campaign_id'=>$campaign,'placement_key'=>'home.promo',
            'impressions'=>1,'clicks'=>1,
        ]);
        $this->assertDatabaseCount('ad_measurement_events',2);
    }

    public function test_atomic_frequency_caps_across_distinct_and_replayed_requests(): void
    {
        $this->creativeReady();
        [$viewer,$device,$token]=$this->member();
        DB::table('ad_placements')->where('key','home.promo')->update([
            'daily_decision_cap'=>1,'daily_impression_cap'=>1,
        ]);
        $payload=['placement'=>'home.promo','request_id'=>(string)Str::uuid()];
        $first=$this->withToken($token)->postJson('/api/v1/ads/decisions',$payload)
            ->assertOk()->json('data.decision_id');
        $this->assertNotNull($first);
        $this->withToken($token)->postJson('/api/v1/ads/decisions',$payload)
            ->assertJsonPath('data.decision_id',$first);
        $this->withToken($token)->postJson('/api/v1/ads/decisions',[
            'placement'=>'home.promo','request_id'=>(string)Str::uuid(),
        ])->assertExactJson(['data'=>null]);
        $this->assertDatabaseCount('ad_decisions',1);
        $window=DB::table('ad_frequency_windows')->first();
        $this->assertSame(1,(int)$window->decisions);
        $this->assertSame(0,(int)$window->impressions);
    }

    public function test_suspension_and_creative_revision_revoke_immediately(): void
    {
        [$sponsor,$creative,$campaign]=$this->creativeReady();
        [$viewer,$device,$token]=$this->member();
        $item=$this->withToken($token)->postJson('/api/v1/ads/decisions',[
            'placement'=>'home.promo','request_id'=>(string)Str::uuid(),
        ])->assertOk()->json('data');
        DB::table('ad_sponsors')->where('id',$sponsor)->update(['status'=>'suspended']);
        $this->withToken($token)->postJson('/api/v1/ads/measurements',[
            'decision_id'=>$item['decision_id'],'event_type'=>'impression',
            'client_event_id'=>(string)Str::uuid(),
            'measurement_token'=>$item['measurement_token'],
            'evidence'=>['visible_duration_ms'=>2000],
        ])->assertNotFound();
        $this->withToken($token)->postJson('/api/v1/ads/decisions',[
            'placement'=>'home.promo','request_id'=>(string)Str::uuid(),
        ])->assertExactJson(['data'=>null]);
        DB::table('ad_sponsors')->where('id',$sponsor)->update(['status'=>'verified']);
        DB::table('ad_creatives')->where('id',$creative)->update([
            'revision'=>2,'status'=>'pending',
        ]);
        $this->withToken($token)->postJson('/api/v1/ads/decisions',[
            'placement'=>'home.promo','request_id'=>(string)Str::uuid(),
        ])->assertExactJson(['data'=>null]);
    }

    public function test_signed_private_asset_requires_current_member_and_signature(): void
    {
        $this->creativeReady();
        [$viewer,$device,$token]=$this->member();
        $item=$this->withToken($token)->postJson('/api/v1/ads/decisions',[
            'placement'=>'home.promo','request_id'=>(string)Str::uuid(),
        ])->assertOk()->json('data');
        $url=$item['creative']['image_url'];
        $path=parse_url($url,PHP_URL_PATH).'?'.parse_url($url,PHP_URL_QUERY);
        $assetResponse=$this->withToken($token)->get($path)->assertOk();
        $cache=(string)$assetResponse->headers->get('Cache-Control');
        $this->assertStringContainsString('private',$cache);
        $this->assertStringContainsString('no-store',$cache);
        $this->assertStringNotContainsString('public',$cache);
        [$other,$d2,$otherToken]=$this->member();
        $this->withToken($otherToken)->get($path)->assertNotFound();
        $this->withToken($token)->get(explode('?',$path)[0]
            .'?decision='.$item['decision_id'])->assertForbidden();
    }

    public function test_administration_is_independently_permissioned_and_audited(): void
    {
        $this->get('/admin/advertising')->assertRedirect(route('orbit.admin.login'));
        $outsider=$this->admin(['users.read','config.manage']);
        $this->be($outsider,'admin');
        $this->get('/admin/advertising')->assertForbidden();
        $readonly=$this->admin(['advertising.read']);
        $this->be($readonly,'admin');
        $this->get('/admin/advertising')->assertOk()
            ->assertSee('Advertisements &amp; Sponsorships',false);
        $this->post('/admin/advertising/sponsors',[
            'display_name'=>'Test Sponsor','legal_name'=>'Test LLC',
            'approved_domain'=>'example.com','reason'=>'Creating test sponsor',
            'confirm'=>'1',
        ])->assertForbidden();
        $creator=$this->admin(['advertising.read','advertising.manage']);
        $this->be($creator,'admin');
        $this->post('/admin/advertising/sponsors',[
            'display_name'=>'Test Sponsor','legal_name'=>'Test LLC',
            'approved_domain'=>'example.com','reason'=>'Creating approved sponsor record',
            'confirm'=>'1',
        ])->assertRedirect();
        $sponsor=DB::table('ad_sponsors')->first();
        $this->post('/admin/advertising/sponsors/'.$sponsor->id.'/status',[
            'status'=>'verified','reason'=>'Verify independent sponsor','confirm'=>'1',
        ])->assertForbidden();
        $reviewer=$this->admin(['advertising.read','advertising.manage','advertising.review',
            'advertising.analytics','advertising.audit']);
        $this->be($reviewer,'admin');
        $this->post('/admin/advertising/sponsors/'.$sponsor->id.'/status',[
            'status'=>'verified','reason'=>'Independent sponsor verification',
            'confirm'=>'1',
        ])->assertRedirect();
        $this->assertDatabaseHas('ad_sponsors',[
            'id'=>$sponsor->id,'status'=>'verified',
        ]);
        $this->assertDatabaseHas('ad_admin_audits',[
            'subject_type'=>'sponsor','subject_id'=>$sponsor->id,
            'old_state'=>'draft','new_state'=>'verified',
        ]);
        $this->get('/admin/advertising/audits')->assertOk()
            ->assertSee('Independent sponsor verification');
        $this->get('/admin/advertising/analytics')->assertOk()
            ->assertDontSee('recipient_user_id');
    }

    public function test_advertising_pages_render_for_super_admin_and_read_only_roles(): void
    {
        // Exercise the actual Blade compiler and render the shared template,
        // including its raw PHP block, even before any records exist.
        foreach ([['*'],['advertising.read']] as $permissions) {
            $this->be($this->admin($permissions),'admin');
            foreach (['sponsors'=>'Sponsor directory','creatives'=>'Creative review queue',
                'campaigns'=>'Campaign management','placements'=>'Placement allowlist'] as $area=>$heading) {
                $this->get('/admin/advertising/'.$area)->assertOk()
                    ->assertSee($heading)->assertSee('class="record-list"',false)
                    ->assertViewHas('canSelfApprove',$permissions===['*']);
            }
        }
    }

    public function test_super_admin_can_verify_and_approve_own_advertising_records_with_audit(): void
    {
        $admin=$this->admin(['*'],'Super Admin');
        $this->be($admin,'admin');
        $confirm=['reason'=>'Super Admin verified advertising record','confirm'=>'1'];

        $this->post('/admin/advertising/sponsors',[
            'display_name'=>'Self approval sponsor','legal_name'=>'Example LLC',
            'approved_domain'=>'example.com',
        ]+$confirm)->assertRedirect();
        $sponsor=DB::table('ad_sponsors')->where('display_name','Self approval sponsor')->first();
        $this->get('/admin/advertising/sponsors')->assertOk()->assertSee('Verify (Super Admin)');
        $this->post('/admin/advertising/sponsors/'.$sponsor->id.'/status',[
            'status'=>'verified',
        ]+$confirm)->assertRedirect();
        $this->assertDatabaseHas('ad_sponsors',[
            'id'=>$sponsor->id,'status'=>'verified','verification_status'=>'verified',
            'created_by'=>$admin->id,'verified_by'=>$admin->id,
        ]);

        $this->post('/admin/advertising/creatives',[
            'sponsor_id'=>$sponsor->id,'title'=>'Self approval artwork',
            'subtitle'=>'Example approved artwork','cta_url'=>'https://example.com/product',
            'asset'=>\Illuminate\Http\UploadedFile::fake()->image('creative.png',600,200),
        ]+$confirm)->assertRedirect();
        $creative=DB::table('ad_creatives')->where('title','Self approval artwork')->first();
        $review='/admin/advertising/creatives/'.$creative->id.'/review';
        $creativePage=$this->get('/admin/advertising/creatives')->assertOk()
            ->assertSee('class="record-card"',false)->assertSee('Review decision')
            ->assertSee('class="record-preview"',false)
            ->assertSee(route('orbit.admin.advertising.creatives.preview',['creative'=>$creative->id]),false)
            ->assertSee(route('orbit.admin.advertising.creatives.review',['creative'=>$creative->id]),false);
        if ($dir=getenv('ORBIT_ADMIN_UI_FIXTURES')) {
            if (!is_dir($dir)) mkdir($dir,0700,true);
            file_put_contents($dir.'/populated-creative.html',$creativePage->getContent());
            file_put_contents($dir.'/creative.png',Storage::disk('local')->get($creative->private_path));
            file_put_contents($dir.'/populated-sponsor.html',$this->get('/admin/advertising/sponsors')->assertOk()->getContent());
        }
        $this->be($this->admin(['advertising.read']),'admin');
        $this->get('/admin/advertising/creatives')->assertOk()
            ->assertSee('Self approval artwork')->assertDontSee('class="record-preview"',false)
            ->assertDontSee(route('orbit.admin.advertising.creatives.review',['creative'=>$creative->id]),false);
        $this->be($admin,'admin');
        $this->post($review,['revision'=>2,'action'=>'approved']+$confirm)->assertStatus(409);
        $this->post($review,['revision'=>1,'action'=>'rejected']+$confirm)->assertForbidden();
        $this->post($review,['revision'=>1,'action'=>'approved']+$confirm)->assertRedirect();
        $this->assertDatabaseHas('ad_creatives',[
            'id'=>$creative->id,'status'=>'approved','submitted_by'=>$admin->id,'reviewed_by'=>$admin->id,
        ]);
        $this->assertDatabaseHas('ad_creative_revisions',[
            'creative_id'=>$creative->id,'revision'=>1,'status'=>'approved','reviewed_by'=>$admin->id,
        ]);

        $this->post('/admin/advertising/campaigns',[
            'name'=>'Self approval campaign','sponsor_id'=>$sponsor->id,'creative_id'=>$creative->id,
            'starts_at'=>now()->subHour()->toDateTimeString(),'ends_at'=>now()->addDay()->toDateTimeString(),
            'priority'=>5,'placements'=>['home.promo'],
        ]+$confirm)->assertRedirect();
        $campaign=DB::table('ad_campaigns')->where('name','Self approval campaign')->first();
        $transition='/admin/advertising/campaigns/'.$campaign->id.'/transition';
        $this->post($transition,['revision'=>1,'status'=>'active']+$confirm)->assertStatus(409);
        $campaignPage=$this->get('/admin/advertising/campaigns')->assertOk()
            ->assertSee('<option value="approved">Approve</option>',false)
            ->assertSee('As Super Admin, approve this draft once.');
        $this->post($transition,['revision'=>2,'status'=>'approved']+$confirm)->assertStatus(409);
        // Direct approval still requires a verified sponsor and the approved creative revision.
        DB::table('ad_sponsors')->where('id',$sponsor->id)->update(['status'=>'suspended']);
        $this->post($transition,['revision'=>1,'status'=>'approved']+$confirm)->assertStatus(409);
        DB::table('ad_sponsors')->where('id',$sponsor->id)->update(['status'=>'verified']);
        DB::table('ad_creatives')->where('id',$creative->id)->update(['status'=>'pending']);
        $this->post($transition,['revision'=>1,'status'=>'approved']+$confirm)->assertStatus(409);
        DB::table('ad_creatives')->where('id',$creative->id)->update(['status'=>'approved']);
        $this->assertDatabaseHas('ad_campaigns',['id'=>$campaign->id,'status'=>'draft','revision'=>1]);
        if ($dir=getenv('ORBIT_ADMIN_UI_FIXTURES')) {
            if (!is_dir($dir)) mkdir($dir,0700,true);
            file_put_contents($dir.'/populated-campaign.html',$campaignPage->getContent());
        }
        $this->post($transition,['revision'=>1,'status'=>'approved']+$confirm)->assertRedirect();
        $this->assertDatabaseHas('ad_campaigns',[
            'id'=>$campaign->id,'status'=>'active','revision'=>2,'created_by'=>$admin->id,'reviewed_by'=>$admin->id,
        ]);
        $this->get('/admin/advertising/campaigns')->assertOk()->assertSee('<option value="paused">Paused</option>',false);
        // The role exception does not enable placements or bypass delivery policy.
        $this->assertDatabaseHas('ad_placements',['key'=>'home.promo','enabled'=>false]);
        foreach ([
            ['sponsor.transition','sponsor',$sponsor->id,'verified'],
            ['creative.review','creative',$creative->id,'approved:1'],
            ['campaign.approve_and_schedule','campaign',$campaign->id,'active:2'],
        ] as [$action,$type,$id,$state]) {
            $this->assertDatabaseHas('ad_admin_audits',[
                'admin_id'=>$admin->id,'action'=>$action,'subject_type'=>$type,
                'subject_id'=>$id,'new_state'=>$state,'reason'=>$confirm['reason'],
            ]);
        }
    }

    public function test_super_admin_quick_campaign_creates_and_approves_every_record_atomically(): void
    {
        $admin=$this->admin(['*']);
        $this->be($admin,'admin');
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-16 15:30:00','UTC'));
        $this->get('/admin/advertising/campaigns?schedule_timezone=Asia%2FKarachi')
            ->assertOk()->assertSee('Create &amp; Launch Campaign',false)
            ->assertSee('name="sponsor_mode"',false)->assertSee('name="creative_mode"',false)
            ->assertSee('Start (Asia/Karachi)');
        $data=[
            'quick_campaign'=>'1','name'=>'One page coffee campaign',
            'sponsor_mode'=>'new','display_name'=>'One page coffee',
            'legal_name'=>'Coffee LLC','approved_domain'=>'example.com','contact'=>'owner@example.com',
            'creative_mode'=>'new','title'=>'Coffee artwork','subtitle'=>'Freshly brewed coffee',
            'cta_url'=>'https://example.com/promo',
            'asset'=>\Illuminate\Http\UploadedFile::fake()->image('coffee.png',600,200),
            'schedule_timezone'=>'Asia/Karachi','starts_at'=>'2026-12-16T20:00',
            'ends_at'=>'2026-12-17T20:00','priority'=>5,'placements'=>['home.promo','moments.promo'],
            'reason'=>'Reviewed sponsor, artwork and schedule','confirm'=>'1',
        ];
        $this->post('/admin/advertising/campaigns/quick',$data)
            ->assertRedirect(route('orbit.admin.advertising.campaigns',['schedule_timezone'=>'Asia/Karachi']))
            ->assertSessionHasNoErrors();
        $campaign=DB::table('ad_campaigns')->where('name',$data['name'])->first();
        $this->assertNotNull($campaign);
        $this->assertDatabaseHas('ad_campaigns',[
            'id'=>$campaign->id,'status'=>'active','revision'=>2,'creative_revision'=>1,
            'starts_at'=>'2026-12-16 15:00:00','ends_at'=>'2026-12-17 15:00:00',
            'created_by'=>$admin->id,'reviewed_by'=>$admin->id,
        ]);
        $this->assertDatabaseHas('ad_sponsors',[
            'id'=>$campaign->sponsor_id,'status'=>'verified','verification_status'=>'verified',
            'created_by'=>$admin->id,'verified_by'=>$admin->id,
        ]);
        $this->assertDatabaseHas('ad_creatives',[
            'id'=>$campaign->creative_id,'status'=>'approved','submitted_by'=>$admin->id,'reviewed_by'=>$admin->id,
        ]);
        $this->assertDatabaseHas('ad_creative_revisions',[
            'creative_id'=>$campaign->creative_id,'revision'=>1,'status'=>'approved','reviewed_by'=>$admin->id,
        ]);
        $contact=DB::table('ad_sponsor_contacts')->where('sponsor_id',$campaign->sponsor_id)->first();
        $this->assertSame('owner@example.com',\Illuminate\Support\Facades\Crypt::decryptString($contact->encrypted_contact));
        $creative=DB::table('ad_creatives')->where('id',$campaign->creative_id)->first();
        Storage::disk('local')->assertExists($creative->private_path);
        foreach (['home.promo','moments.promo'] as $slot) {
            $this->assertDatabaseHas('ad_campaign_placements',['campaign_id'=>$campaign->id,'placement_key'=>$slot]);
            $this->assertDatabaseHas('ad_placements',['key'=>$slot,'enabled'=>false]);
        }
        foreach ([
            ['sponsor.created',$campaign->sponsor_id,'draft'],
            ['sponsor.transition',$campaign->sponsor_id,'verified'],
            ['creative.submitted',$campaign->creative_id,'pending:1'],
            ['creative.review',$campaign->creative_id,'approved:1'],
            ['campaign.created',$campaign->id,'draft:1'],
            ['campaign.approve_and_schedule',$campaign->id,'active:2'],
        ] as [$action,$id,$state]) {
            $this->assertDatabaseHas('ad_admin_audits',[
                'action'=>$action,'subject_id'=>$id,'new_state'=>$state,'admin_id'=>$admin->id,'reason'=>$data['reason'],
            ]);
        }
        $this->get('/admin/advertising/campaigns?schedule_timezone=Asia%2FKarachi')
            ->assertOk()->assertSee('One page coffee — example.com')->assertSee('Coffee artwork — One page coffee');
        // Reuse both records with a future schedule, without uploading or
        // granting global or placement permission.
        config(['orbit_advertising.enabled'=>false]);
        $reuse=array_replace($data,[
            'name'=>'Reuse approved creative','sponsor_mode'=>'existing','sponsor_id'=>$campaign->sponsor_id,
            'creative_mode'=>'existing','creative_id'=>$campaign->creative_id,
            'starts_at'=>'2026-12-17T20:00','ends_at'=>'2026-12-18T20:00',
        ]);
        unset($reuse['asset']);
        $this->post('/admin/advertising/campaigns/quick',$reuse)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('ad_campaigns',[
            'name'=>$reuse['name'],'sponsor_id'=>$campaign->sponsor_id,'creative_id'=>$campaign->creative_id,'status'=>'scheduled',
        ]);
        $this->assertDatabaseCount('ad_sponsors',1);
        $this->assertDatabaseCount('ad_creatives',1);
        $this->assertDatabaseCount('ad_campaigns',2);
        $this->assertFalse(app(\App\Modules\Advertising\Services\AdvertisingPolicy::class)->available());
        $this->travelBack();
    }

    public function test_quick_campaign_rejects_invalid_assets_and_unauthorized_approval_without_partial_records(): void
    {
        $data=[
            'quick_campaign'=>'1','name'=>'Rejected quick campaign',
            'sponsor_mode'=>'new','display_name'=>'Invalid launch sponsor','legal_name'=>'Example LLC',
            'approved_domain'=>'example.com','creative_mode'=>'new','title'=>'Artwork','subtitle'=>'Description',
            'cta_url'=>'https://other.example/promo','schedule_timezone'=>'UTC',
            'starts_at'=>now()->subHour()->toDateTimeString(),'ends_at'=>now()->addDay()->toDateTimeString(),
            'priority'=>5,'placements'=>['moments.promo'],'reason'=>'Test rejection and cleanup','confirm'=>'1',
        ];
        $this->be($this->admin(['advertising.read','advertising.manage','advertising.review']),'admin');
        $this->get('/admin/advertising/campaigns')->assertOk()->assertDontSee('Create &amp; Launch Campaign',false);
        $this->post('/admin/advertising/campaigns/quick',$data)->assertForbidden();
        $this->be($this->admin(['*']),'admin');
        $this->post('/admin/advertising/campaigns/quick',$data+[
            'asset'=>\Illuminate\Http\UploadedFile::fake()->image('wrong-domain.png',600,200),
        ])->assertRedirect()->assertSessionHasErrors('cta_url');
        $this->assertDatabaseCount('ad_sponsors',0);
        $this->assertDatabaseCount('ad_creatives',0);
        $this->assertDatabaseCount('ad_campaigns',0);
        $this->assertDatabaseCount('ad_admin_audits',0);
        $this->assertSame([],Storage::disk('local')->allFiles('advertising/creatives'));
        $this->post('/admin/advertising/campaigns/quick',array_replace($data,[
            'cta_url'=>'https://example.com/promo',
            'asset'=>\Illuminate\Http\UploadedFile::fake()->image('too-small.png',10,10),
        ]))->assertRedirect()->assertSessionHasErrors('asset');
        $this->assertDatabaseCount('ad_sponsors',0);
        $this->assertSame([],Storage::disk('local')->allFiles('advertising/creatives'));
        [$sponsor,$creative,$campaign]=$this->creativeReady();
        $this->post('/admin/advertising/campaigns/quick',array_replace($data,[
            'sponsor_mode'=>'existing','sponsor_id'=>$sponsor,
            'creative_mode'=>'existing','creative_id'=>$creative,
            'confirm'=>'0',
        ]))->assertRedirect()->assertSessionHasErrors('confirm');
        DB::table('ad_sponsors')->where('id',$sponsor)->update(['status'=>'suspended']);
        $this->post('/admin/advertising/campaigns/quick',array_replace($data,[
            'sponsor_mode'=>'existing','sponsor_id'=>$sponsor,
            'creative_mode'=>'existing','creative_id'=>$creative,
        ]))->assertRedirect()->assertSessionHasErrors('sponsor_id');
        $this->assertDatabaseCount('ad_campaigns',1);
    }

    public function test_super_admin_approval_automatically_schedules_and_completes_campaign(): void
    {
        [$sponsor,$creative,$campaign]=$this->creativeReady();
        $admin=$this->admin(['*'],'Super Admin');
        $this->be($admin,'admin');
        $start=now('UTC')->addHour()->startOfSecond();
        $end=$start->copy()->addHour();
        DB::table('ad_campaigns')->where('id',$campaign)->update([
            'status'=>'draft','revision'=>1,'starts_at'=>$start,'ends_at'=>$end,'created_by'=>$admin->id,
        ]);
        $confirm=['reason'=>'Approve future advertising campaign','confirm'=>'1'];
        $transition='/admin/advertising/campaigns/'.$campaign.'/transition';
        $this->post($transition,['revision'=>1,'status'=>'approved']+$confirm)->assertRedirect();
        $this->assertDatabaseHas('ad_campaigns',[
            'id'=>$campaign,'status'=>'scheduled','revision'=>2,'reviewed_by'=>$admin->id,
        ]);
        $this->assertDatabaseHas('ad_admin_audits',[
            'subject_id'=>$campaign,'admin_id'=>$admin->id,'action'=>'campaign.approve_and_schedule',
            'old_state'=>'draft:1','new_state'=>'scheduled:2',
        ]);
        $this->artisan('orbit:advertising:campaigns')->assertExitCode(0);
        $this->assertDatabaseHas('ad_campaigns',['id'=>$campaign,'status'=>'scheduled','revision'=>2]);
        [$viewer,$device,$token]=$this->member();
        $decision=fn()=> $this->withToken($token)->postJson('/api/v1/ads/decisions',[
            'placement'=>'home.promo','request_id'=>(string)Str::uuid(),
        ])->assertOk()->json('data');
        $this->assertNull($decision());
        $this->travelTo($start);
        // Delivery is date-scoped even before the minute scheduler updates the status.
        $this->assertNotNull($decision());
        $this->artisan('orbit:advertising:campaigns')->assertExitCode(0);
        $this->assertDatabaseHas('ad_campaigns',['id'=>$campaign,'status'=>'active','revision'=>3]);
        $this->assertDatabaseHas('ad_admin_audits',[
            'subject_id'=>$campaign,'admin_id'=>$admin->id,'action'=>'campaign.calendar','new_state'=>'active:3',
        ]);
        $this->post($transition,['revision'=>3,'status'=>'paused']+$confirm)->assertRedirect();
        $this->artisan('orbit:advertising:campaigns')->assertExitCode(0);
        $this->assertDatabaseHas('ad_campaigns',['id'=>$campaign,'status'=>'paused','revision'=>4]);
        $this->assertNull($decision());
        $this->post($transition,['revision'=>4,'status'=>'active']+$confirm)->assertRedirect();
        $this->assertDatabaseHas('ad_campaigns',['id'=>$campaign,'status'=>'active','revision'=>5]);
        $this->travelTo($end);
        $this->assertNull($decision());
        $this->artisan('orbit:advertising:campaigns')->assertExitCode(0);
        $this->artisan('orbit:advertising:campaigns')->assertExitCode(0);
        $this->assertDatabaseHas('ad_campaigns',['id'=>$campaign,'status'=>'completed','revision'=>6]);
        $this->assertDatabaseHas('ad_admin_audits',[
            'subject_id'=>$campaign,'admin_id'=>$admin->id,'action'=>'campaign.calendar','new_state'=>'completed:6',
        ]);
        $this->assertSame(2,DB::table('ad_admin_audits')->where('subject_id',$campaign)->where('action','campaign.calendar')->count());
        // Expired drafts must be edited before approval; they are never published.
        DB::table('ad_campaigns')->where('id',$campaign)->update(['status'=>'draft','revision'=>7,'reviewed_by'=>null,'reviewed_at'=>null]);
        $this->postJson($transition,['revision'=>7,'status'=>'approved']+$confirm)->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertDatabaseHas('ad_campaigns',['id'=>$campaign,'status'=>'draft','revision'=>7]);
        $this->travelBack();
    }

    public function test_uploaded_creative_must_be_reviewed_by_independent_operator_and_revised_again(): void
    {
        [$sponsor,$existing,$campaign]=$this->creativeReady();
        $manager=$this->admin(['advertising.read','advertising.manage','advertising.review']);
        $this->be($manager,'admin');
        $data=[
            'sponsor_id'=>$sponsor,'title'=>'Original Sponsor Artwork',
            'subtitle'=>'Reviewed static asset with original copy',
            'cta_url'=>'https://example.com/original',
            'asset'=>\Illuminate\Http\UploadedFile::fake()->image('creative.png',600,200),
            'reason'=>'Submit original approved domain creative','confirm'=>'1',
        ];
        $this->post('/admin/advertising/creatives',$data)->assertRedirect();
        $creative=DB::table('ad_creatives')->where('title','Original Sponsor Artwork')->first();
        $this->assertNotNull($creative);
        $this->assertSame('pending',$creative->status);
        $this->assertSame('image/png',$creative->mime);
        $this->assertDatabaseHas('ad_creative_revisions',[
            'creative_id'=>$creative->id,'revision'=>1,'status'=>'pending',
            'title'=>'Original Sponsor Artwork',
        ]);
        Storage::disk('local')->assertExists($creative->private_path);
        // Stage 4: digest must represent sanitized stored bytes, never a
        // pre-review original carrying EXIF/GPS or appended upload metadata.
        $sanitized=Storage::disk('local')->get($creative->private_path);
        $this->assertSame(hash('sha256',$sanitized),$creative->sha256);
        $this->assertSame('image/png',getimagesizefromstring($sanitized)['mime']);
        $this->post('/admin/advertising/creatives/'.$creative->id.'/review',[
            'revision'=>1,'action'=>'approved',
            'reason'=>'Attempt creator self review','confirm'=>'1',
        ])->assertForbidden();

        $reviewer=$this->admin(['advertising.read','advertising.review']);
        $this->be($reviewer,'admin');
        $this->post('/admin/advertising/creatives/'.$creative->id.'/review',[
            'revision'=>2,'action'=>'approved',
            'reason'=>'Intentionally stale creative review','confirm'=>'1',
        ])->assertStatus(409);
        $this->post('/admin/advertising/creatives/'.$creative->id.'/review',[
            'revision'=>1,'action'=>'approved',
            'reason'=>'Reviewed the exact static image','confirm'=>'1',
        ])->assertRedirect();
        $this->assertDatabaseHas('ad_creatives',[
            'id'=>$creative->id,'revision'=>1,'status'=>'approved',
            'reviewed_by'=>$reviewer->id,
        ]);
        $this->assertDatabaseHas('ad_creative_revisions',[
            'creative_id'=>$creative->id,'revision'=>1,'status'=>'approved',
            'reviewed_by'=>$reviewer->id,
        ]);

        $this->be($manager,'admin');
        $data['title']='Revised Creative Artwork';
        $data['asset']=\Illuminate\Http\UploadedFile::fake()->image('revision.jpg',600,200);
        $this->post('/admin/advertising/creatives/'.$creative->id.'/revise',$data)
            ->assertRedirect();
        $this->assertDatabaseHas('ad_creatives',[
            'id'=>$creative->id,'revision'=>2,'status'=>'pending','reviewed_by'=>null,
        ]);
        $this->assertDatabaseHas('ad_creative_revisions',[
            'creative_id'=>$creative->id,'revision'=>1,'status'=>'approved',
            'title'=>'Original Sponsor Artwork',
        ]);
        $this->assertDatabaseHas('ad_creative_revisions',[
            'creative_id'=>$creative->id,'revision'=>2,'status'=>'pending',
            'title'=>'Revised Creative Artwork',
        ]);
        $this->assertSame(2,DB::table('ad_creative_revisions')
            ->where('creative_id',$creative->id)->count());
    }

    public function test_admin_directories_reach_older_records_and_preserve_campaign_form_selections(): void
    {
        [$sponsor,$creative,$campaign]=$this->creativeReady();
        $manager=$this->admin(['advertising.read','advertising.manage','advertising.analytics','advertising.audit']);
        $this->be($manager,'admin');
        DB::table('ad_sponsors')->where('id',$sponsor)->update(['display_name'=>'ZZZ older sponsor','created_at'=>now()->subYears(2)]);
        DB::table('ad_creatives')->where('id',$creative)->update(['title'=>'Older creative target','created_at'=>now()->subYears(2)]);
        DB::table('ad_campaigns')->where('id',$campaign)->update(['name'=>'Older campaign target','created_at'=>now()->subYears(2)]);
        $sp=DB::table('ad_sponsors')->where('id',$sponsor)->first();
        $cr=DB::table('ad_creatives')->where('id',$creative)->first();
        $ca=DB::table('ad_campaigns')->where('id',$campaign)->first();
        $sponsors=[];$creatives=[];$campaigns=[];$audits=[];$daily=[];
        for($i=0;$i<151;$i++){
            $sid=(string)Str::uuid();$cid=(string)Str::uuid();$aid=(string)Str::uuid();
            $sponsors[]=array_replace((array)$sp,['id'=>$sid,'display_name'=>'AAA sponsor '.sprintf('%03d',$i),'created_at'=>now(),'updated_at'=>now()]);
            $creatives[]=array_replace((array)$cr,['id'=>$cid,'sponsor_id'=>$sid,'title'=>'Recent creative '.$i,'created_at'=>now(),'updated_at'=>now()]);
            $campaigns[]=array_replace((array)$ca,['id'=>$aid,'sponsor_id'=>$sid,'creative_id'=>$cid,'name'=>'Recent campaign '.$i,'created_at'=>now(),'updated_at'=>now()]);
            $daily[]=['campaign_id'=>$aid,'placement_key'=>'home.promo','day_utc'=>now()->toDateString(),'impressions'=>0,'clicks'=>0,'updated_at'=>now()];
            $audits[]=['id'=>(string)Str::uuid(),'admin_id'=>$manager->id,'action'=>'campaign.created','subject_type'=>'campaign','subject_id'=>$aid,'reason'=>'Recent audited fixture','created_at'=>now()];
        }
        DB::table('ad_sponsors')->insert($sponsors);
        DB::table('ad_creatives')->insert($creatives);
        DB::table('ad_campaigns')->insert($campaigns);
        DB::table('ad_daily_aggregates')->insert($daily);
        DB::table('ad_admin_audits')->insert($audits);
        DB::table('ad_daily_aggregates')->insert(['campaign_id'=>$campaign,'placement_key'=>'home.promo','day_utc'=>'2024-01-01','impressions'=>17,'clicks'=>3,'updated_at'=>now()]);
        DB::table('ad_admin_audits')->insert(['id'=>(string)Str::uuid(),'admin_id'=>$manager->id,'action'=>'campaign.created','subject_type'=>'campaign','subject_id'=>$campaign,'reason'=>'Older audited fixture','created_at'=>'2024-01-01 00:00:00']);
        $this->get('/admin/advertising/sponsors')->assertOk()->assertDontSee('ZZZ older sponsor');
        $this->get('/admin/advertising/sponsors?page=7')->assertOk()->assertSee('ZZZ older sponsor')->assertSee($sponsor);
        $this->get('/admin/advertising/sponsors?query='.urlencode('ZZZ older').'&status=verified')->assertOk()->assertSee($sponsor);
        $this->get('/admin/advertising/creatives?page=7')->assertOk()->assertSee('Older creative target')->assertSee($creative);
        $this->get('/admin/advertising/creatives?query='.$creative)->assertOk()->assertSee('ZZZ older sponsor');
        $this->get('/admin/advertising/campaigns?page=7')->assertOk()->assertSee('Older campaign target');
        $page=$this->get('/admin/advertising/campaigns?query='.$campaign)->assertOk()
            ->assertSee('Older creative target')->assertSee('value="'.$sponsor.'"',false)
            ->assertSee('value="'.$creative.'"',false);
        $this->assertMatchesRegularExpression('/value="home\\.promo"\\s+checked(?:="checked")?> Home promo<\\/label>/', $page->getContent());
        $this->get('/admin/advertising/analytics?page=7')->assertOk()->assertSee('2024-01-01');
        $this->get('/admin/advertising/analytics?from=2024-01-01&to=2024-01-01&campaign_id='.$campaign)->assertOk()->assertSee('2024-01-01');
        $this->get('/admin/advertising/audits?page=7')->assertOk()->assertSee('Older audited fixture');
        $this->get('/admin/advertising/audits?to=2024-01-01')->assertOk()->assertSee('Older audited fixture')->assertDontSee('Recent audited fixture');
        $this->get('/admin/advertising/campaigns?status=unknown')->assertRedirect();
        $this->post('/admin/advertising/campaigns/'.$campaign.'/edit',[
            'revision'=>3,'name'=>'Older campaign edited','sponsor_id'=>$sponsor,'creative_id'=>$creative,
            'starts_at'=>now()->subHour()->format('Y-m-d H:i:s'),'ends_at'=>now()->addDay()->format('Y-m-d H:i:s'),
            'priority'=>5,'placements'=>['home.promo'],'reason'=>'Keep existing placement on revision','confirm'=>'1',
        ])->assertRedirect();
        $this->assertDatabaseHas('ad_campaign_placements',['campaign_id'=>$campaign,'placement_key'=>'home.promo']);
        $this->assertDatabaseHas('ad_campaigns',['id'=>$campaign,'revision'=>4,'status'=>'draft']);
        $this->be($this->admin(['advertising.read']),'admin');
        $this->get('/admin/advertising/campaigns?query='.$campaign)->assertOk()->assertDontSee('Save Revised Campaign');
        $this->post('/admin/advertising/campaigns/'.$campaign.'/edit',[])->assertForbidden();
        $this->get('/admin/advertising/audits')->assertForbidden();
    }

    public function test_campaign_local_timezone_create_edit_display_and_validation(): void
    {
        [$sponsor,$creative,$existing]=$this->creativeReady();
        $this->be($this->admin(['*']),'admin');
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-16 15:30:00','UTC'));
        $data=[
            'name'=>'Karachi schedule','sponsor_id'=>$sponsor,'creative_id'=>$creative,
            'schedule_timezone'=>'Asia/Karachi',
            'starts_at'=>'2026-12-16T20:00','ends_at'=>'2026-12-17T00:30:15',
            'priority'=>5,'placements'=>['moments.promo'],
            'reason'=>'Verify local scheduling conversion','confirm'=>'1',
        ];
        $this->post('/admin/advertising/campaigns',$data)->assertRedirect()->assertSessionHasNoErrors();
        $campaign=DB::table('ad_campaigns')->where('name','Karachi schedule')->first();
        $this->assertNotNull($campaign);
        $this->assertSame('2026-12-16 15:00:00',$campaign->starts_at);
        $this->assertSame('2026-12-16 19:30:15',$campaign->ends_at);
        $this->get('/admin/advertising/campaigns?query='.$campaign->id.'&schedule_timezone=Asia%2FKarachi')
            ->assertOk()->assertSee('Start (Asia/Karachi)')->assertSee('value="2026-12-16T20:00:00"',false)
            ->assertSee('value="2026-12-17T00:30:15"',false);
        $this->get('/admin/advertising/campaigns?query='.$campaign->id.'&schedule_timezone=America%2FNew_York')
            ->assertOk()->assertSee('value="2026-12-16T10:00:00"',false);
        $this->assertDatabaseHas('ad_campaigns',['id'=>$campaign->id,'starts_at'=>'2026-12-16 15:00:00']);
        $this->post('/admin/advertising/campaigns/'.$campaign->id.'/edit',array_replace($data,[
            'revision'=>1,'schedule_timezone'=>'America/New_York',
            'starts_at'=>'2026-12-16T10:00:00','ends_at'=>'2026-12-16T14:30:15',
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('ad_campaigns',[
            'id'=>$campaign->id,'revision'=>2,'starts_at'=>'2026-12-16 15:00:00','ends_at'=>'2026-12-16 19:30:15',
        ]);
        $this->post('/admin/advertising/campaigns/'.$campaign->id.'/transition',[
            'revision'=>2,'status'=>'approved','reason'=>'Approve current local schedule','confirm'=>'1',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('ad_campaigns',['id'=>$campaign->id,'status'=>'active']);
        foreach ([
            ['schedule_timezone'=>'Invalid/Zone','error'=>'schedule_timezone'],
            ['starts_at'=>'2026-02-30T20:00','error'=>'starts_at'],
            ['ends_at'=>'2026-12-16T19:00','error'=>'ends_at'],
            ['schedule_timezone'=>'America/New_York','starts_at'=>'2026-03-08T02:30','error'=>'starts_at'],
            ['schedule_timezone'=>'America/New_York','starts_at'=>'2026-11-01T01:30','error'=>'starts_at'],
        ] as $invalid) {
            $error=$invalid['error'];
            unset($invalid['error']);
            $this->post('/admin/advertising/campaigns',array_replace($data,$invalid))
                ->assertRedirect()->assertSessionHasErrors($error);
        }
        $this->assertSame(1,DB::table('ad_campaigns')->where('name','Karachi schedule')->count());
        $this->travelBack();
    }

    public function test_campaign_edits_invalidate_approval_and_scheduled_state_is_time_scoped(): void
    {
        [$sponsor,$creative,$campaign]=$this->creativeReady();
        [$viewer,$device,$token]=$this->member();
        $before=$this->withToken($token)->postJson('/api/v1/ads/decisions',[
            'placement'=>'home.promo','request_id'=>(string)Str::uuid(),
        ])->assertOk()->json('data');
        $this->assertNotNull($before);
        $manager=$this->admin(['advertising.read','advertising.manage','advertising.review']);
        $this->be($manager,'admin');
        $this->post('/admin/advertising/campaigns/'.$campaign.'/edit',[
            'revision'=>3,'name'=>'Reviewed edited campaign','sponsor_id'=>$sponsor,
            'creative_id'=>$creative,
            'starts_at'=>now()->subMinutes(3)->format('Y-m-d H:i:s'),
            'ends_at'=>now()->addHours(6)->format('Y-m-d H:i:s'),
            'priority'=>3,'placements'=>['home.promo'],
            'reason'=>'Material campaign edit resets approval','confirm'=>'1',
        ])->assertRedirect();
        $this->assertDatabaseHas('ad_campaigns',[
            'id'=>$campaign,'status'=>'draft','revision'=>4,
            'created_by'=>$manager->id,'reviewed_by'=>null,
        ]);
        $this->withToken($token)->postJson('/api/v1/ads/decisions',[
            'placement'=>'home.promo','request_id'=>(string)Str::uuid(),
        ])->assertExactJson(['data'=>null]);
        // Neither the creator nor an independent non-Super Admin reviewer
        // may skip the submission step.
        $this->get('/admin/advertising/campaigns')->assertOk()
            ->assertDontSee('<option value="approved">Approved</option>',false);
        $this->post('/admin/advertising/campaigns/'.$campaign.'/transition',[
            'revision'=>4,'status'=>'approved',
            'reason'=>'Attempt direct approval of draft','confirm'=>'1',
        ])->assertStatus(409);
        $reviewer=$this->admin(['advertising.read','advertising.review']);
        $this->be($reviewer,'admin');
        $this->get('/admin/advertising/campaigns')->assertOk()
            ->assertDontSee('<option value="approved">Approved</option>',false);
        $this->post('/admin/advertising/campaigns/'.$campaign.'/transition',[
            'revision'=>4,'status'=>'approved',
            'reason'=>'Attempt direct independent approval','confirm'=>'1',
        ])->assertStatus(409);
        $this->be($manager,'admin');
        $this->post('/admin/advertising/campaigns/'.$campaign.'/transition',[
            'revision'=>4,'status'=>'pending',
            'reason'=>'Submit modified campaign for review','confirm'=>'1',
        ])->assertRedirect();
        $this->post('/admin/advertising/campaigns/'.$campaign.'/transition',[
            'revision'=>5,'status'=>'approved',
            'reason'=>'Cannot self approve own campaign','confirm'=>'1',
        ])->assertForbidden();
        $this->be($reviewer,'admin');
        $this->post('/admin/advertising/campaigns/'.$campaign.'/transition',[
            'revision'=>5,'status'=>'approved',
            'reason'=>'Independently approve revised campaign','confirm'=>'1',
        ])->assertRedirect();
        $this->be($manager,'admin');
        $this->post('/admin/advertising/campaigns/'.$campaign.'/transition',[
            'revision'=>6,'status'=>'scheduled',
            'reason'=>'Schedule independently approved campaign','confirm'=>'1',
        ])->assertRedirect();
        $this->assertDatabaseHas('ad_campaigns',[
            'id'=>$campaign,'status'=>'scheduled','revision'=>7,
        ]);
        $decision=$this->withToken($token)->postJson('/api/v1/ads/decisions',[
            'placement'=>'home.promo','request_id'=>(string)Str::uuid(),
        ])->assertOk()->json('data');
        $this->assertNotNull($decision);
        $this->post('/admin/advertising/campaigns/'.$campaign.'/transition',[
            'revision'=>7,'status'=>'paused',
            'reason'=>'Pause scheduled campaign immediately','confirm'=>'1',
        ])->assertRedirect();
        $this->withToken($token)->postJson('/api/v1/ads/decisions',[
            'placement'=>'home.promo','request_id'=>(string)Str::uuid(),
        ])->assertExactJson(['data'=>null]);
    }

    public function test_sponsor_destination_edit_removes_verification_immediately(): void
    {
        [$sponsor,$creative,$campaign]=$this->creativeReady();
        $manager=$this->admin(['advertising.read','advertising.manage']);
        $this->be($manager,'admin');
        $this->post('/admin/advertising/sponsors/'.$sponsor.'/edit',[
            'display_name'=>'Updated sponsor name',
            'legal_name'=>'Updated corporate entity',
            'approved_domain'=>'newdomain.example',
            'reason'=>'Review updated domain verification needed',
            'confirm'=>'1',
        ])->assertRedirect();
        $this->assertDatabaseHas('ad_sponsors',[
            'id'=>$sponsor,'status'=>'draft',
            'verification_status'=>'pending','verified_by'=>null,
            'approved_domain'=>'newdomain.example',
        ]);
        [$viewer,$dev,$token]=$this->member();
        $this->withToken($token)->postJson('/api/v1/ads/decisions',[
            'placement'=>'home.promo','request_id'=>(string)Str::uuid(),
        ])->assertExactJson(['data'=>null]);
    }

    public function test_rejects_unsafe_domain_and_unapproved_campaign_mutations(): void
    {
        $this->creativeReady();
        $creator=$this->admin(['advertising.read','advertising.manage']);
        $this->be($creator,'admin');
        $this->post('/admin/advertising/sponsors',[
            'display_name'=>'Unsafe','legal_name'=>'Unsafe LLC',
            'approved_domain'=>'127.0.0.1','reason'=>'Reject local host domains',
            'confirm'=>'1',
        ])->assertStatus(422);
        $this->post('/admin/advertising/campaigns',[
            'name'=>'Bad campaign','sponsor_id'=>(string)Str::uuid(),
            'creative_id'=>(string)Str::uuid(),
            'starts_at'=>now()->toDateTimeString(),
            'ends_at'=>now()->addDay()->toDateTimeString(),
            'priority'=>5,'placements'=>['messages.private'],
            'reason'=>'Never advertise on private messages','confirm'=>'1',
        ])->assertSessionHasErrors();
    }
    public function test_m26_five_placements_remain_off_until_individually_approved(): void
    {
        [$owner,$device,$token]=$this->member();
        foreach (['home.promo','map.pin','person.panel',
            'moments.promo','stories.interstitial'] as $key) {
            $this->assertDatabaseHas('ad_placements',['key'=>$key,'enabled'=>0]);
            $this->assertFalse($this->withToken($token)
                ->getJson('/api/v1/ads/capabilities')
                ->assertOk()->json('data.placements')[$key]);
        }
        $this->assertSame(3,(int)config('orbit_advertising.cadence.map_max_pins'));
        $this->assertSame(4,(int)config('orbit_advertising.cadence.moments_every'));
        $this->assertSame(8,(int)config('orbit_advertising.cadence.stories_max_per_day'));
        $this->assertFalse((bool)config('orbit_advertising.google_fallback_enabled'));
        $this->assertFalse((bool)config('orbit_advertising.rewarded_video_enabled'));
    }

    public function test_m26_sponsored_map_uses_only_public_viewport_and_requires_approved_venue(): void
    {
        [$sponsor,$creative,$campaign]=$this->creativeReady();
        [$owner,$device,$token]=$this->member();
        DB::table('ad_placements')->where('key','map.pin')->update([
            'enabled'=>true,'daily_decision_cap'=>8,'daily_impression_cap'=>8,
        ]);
        DB::table('ad_campaign_placements')->insert([
            'campaign_id'=>$campaign,'placement_key'=>'map.pin','created_at'=>now(),
        ]);
        DB::table('ad_sponsors')->where('id',$sponsor)->update([
            'venue_address'=>'10 Sample Street, Example City',
            'venue_latitude'=>30.2045000,'venue_longitude'=>71.4567000,
            'venue_hours'=>'9 AM to 5 PM',
        ]);
        $uri='/api/v1/ads/map-pins?south=30.1&north=30.3&west=71.4&east=71.5';
        $pins=$this->withToken($token)->getJson($uri)
            ->assertOk()->json('data.pins');
        $this->assertCount(1,$pins);
        $this->assertSame('map.pin',$pins[0]['placement']);
        $this->assertSame('10 Sample Street, Example City',$pins[0]['map']['address']);
        $this->assertSame(30.2045,$pins[0]['map']['latitude']);
        $this->assertArrayNotHasKey('user_id',$pins[0]);
        $this->assertArrayNotHasKey('viewer_location',$pins[0]);
        $this->withToken($token)->getJson(
            '/api/v1/ads/map-pins?south=40&north=41&west=80&east=81')
            ->assertOk()->assertJsonCount(0,'data.pins');
        $this->withToken($token)->getJson(
            '/api/v1/ads/map-pins?south=-90&north=90&west=-180&east=180')
            ->assertOk()->assertJsonCount(0,'data.pins');
    }

    public function test_m26_signed_hide_blocks_campaign_without_inventing_impressions(): void
    {
        [$sponsor,$creative,$campaign]=$this->creativeReady();
        [$owner,$device,$token]=$this->member();
        $decision=$this->withToken($token)->postJson('/api/v1/ads/decisions',[
            'placement'=>'home.promo','request_id'=>(string)Str::uuid(),
        ])->assertOk()->json('data');
        $this->withToken($token)->postJson('/api/v1/ads/measurements',[
            'decision_id'=>$decision['decision_id'],'event_type'=>'hide',
            'client_event_id'=>(string)Str::uuid(),
            'measurement_token'=>$decision['measurement_token'],
        ])->assertOk()->assertJsonPath('data.accepted',true);
        $this->assertDatabaseHas('ad_viewer_suppressions',[
            'campaign_id'=>$campaign,'action'=>'hide',
        ]);
        $this->withToken($token)->postJson('/api/v1/ads/decisions',[
            'placement'=>'home.promo','request_id'=>(string)Str::uuid(),
        ])->assertOk()->assertExactJson(['data'=>null]);
        $this->assertSame(0,(int)DB::table('ad_daily_aggregates')->sum('clicks'));
        $this->assertSame(0,(int)DB::table('ad_daily_aggregates')->sum('impressions'));
    }

    public function test_active_sos_suppresses_ads_for_initiator_and_trusted_responder(): void
    {
        [$sponsor,$creative,$campaign]=$this->creativeReady();
        [$initiator,$device,$initiatorToken]=$this->member();
        [$responder,$device2,$responderToken]=$this->member();
        $id=(string)Str::uuid();
        DB::table('sos_incidents')->insert([
            'id'=>$id,'initiator_id'=>$initiator->id,
            'client_id'=>(string)Str::uuid(),
            'request_hash'=>str_repeat('b',64),'status'=>'active',
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::table('sos_recipients')->insert([
            'id'=>(string)Str::uuid(),'incident_id'=>$id,
            'user_id'=>$responder->id,'source'=>'trusted',
            'state'=>'pending','created_at'=>now(),'updated_at'=>now(),
        ]);
        foreach([$initiatorToken,$responderToken] as $token){
            $this->withToken($token)->getJson('/api/v1/ads/capabilities')
                ->assertOk()->assertJsonPath('data.available',false);
            $this->withToken($token)->postJson('/api/v1/ads/decisions',[
                'placement'=>'home.promo','request_id'=>(string)Str::uuid(),
            ])->assertOk()->assertExactJson(['data'=>null]);
        }
        DB::table('sos_incidents')->where('id',$id)->update([
            'status'=>'resolved','closed_at'=>now(),'updated_at'=>now(),
        ]);
        $this->withToken($initiatorToken)->getJson('/api/v1/ads/capabilities')
            ->assertOk()->assertJsonPath('data.available',true);
    }

    public function test_verified_gold_account_is_ad_free(): void
    {
        [$owner,$device,$token]=$this->member();
        config([
            'orbit_billing.sandbox_enabled'=>true,
            'orbit_billing.binding_key'=>base64_encode(str_repeat('G',32)),
        ]);
        $product=(string)Str::uuid();
        DB::table('billing_products')->insert([
            'id'=>$product,'tier'=>'gold','provider'=>'google','environment'=>'sandbox',
            'product_id'=>'orbit.gold.monthly','base_plan_id'=>'monthly','interval'=>'month',
            'enabled'=>true,'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::table('billing_subscriptions')->insert([
            'id'=>(string)Str::uuid(),'user_id'=>$owner->id,'product_id'=>$product,
            'provider'=>'google','environment'=>'sandbox','lineage_hash'=>str_repeat('a',64),
            'reference_cipher'=>'sandbox-proof','state'=>'active','starts_at'=>now()->subDay(),
            'ends_at'=>now()->addDay(),'auto_renew'=>true,'ack_state'=>'acknowledged',
            'verified_at'=>now(),'next_check_at'=>now()->addDay(),'revision'=>1,
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $this->withToken($token)->getJson('/api/v1/ads/capabilities')
            ->assertOk()->assertJsonPath('data.available',false);
        DB::table('billing_subscriptions')->where('user_id',$owner->id)
            ->update(['ends_at'=>now()->subMinute()]);
        $this->withToken($token)->getJson('/api/v1/ads/capabilities')
            ->assertOk()->assertJsonPath('data.available',true);

}
