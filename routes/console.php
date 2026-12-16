<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('orbit:circles:expire', function () {
    $count = app(\App\Modules\Circle\Services\CircleTemporaryLifecycle::class)->archiveDue();
    $this->info('Expired Circle archives: '.$count);
})->purpose('Archive temporary Circles after 72 hours');

Schedule::command('orbit:circles:expire')->hourly();

Artisan::command('orbit:circles:expiry-notices', function () {
    $count=app(\App\Modules\Circle\Services\CircleTemporaryLifecycle::class)->queueExpiryNotices();
    $this->info('Temporary Circle notices queued: '.$count);
})->purpose('Queue minimal Circle expiring soon events');

Schedule::command('orbit:circles:expiry-notices')->hourly();

Artisan::command('orbit:circles:retention-review {--purge} {--confirmation=}', function () {
    $lifecycle=app(\App\Modules\Circle\Services\CircleTemporaryLifecycle::class);
    $count=$lifecycle->eligibleForRetentionReviewCount();
    $this->info('Temporary Circles eligible for 30-day retention review: '.$count);
    if(!$this->option('purge')) return;
    $purged=$lifecycle->purgeReviewed(25,(string)$this->option('confirmation'));
    $this->info('Audited, authorized temporary Circle purges: '.$purged);
})->purpose('Preview Circle retention eligibility; explicit audited purge is separately gated');

/**
 * Configured transport only; zero network activity while Firebase is OFF.
 * Replaying outbox data is idempotent and never sends Circle private content.
 */
Artisan::command('orbit:circles:firebase-publish', function () {
    $count = app(\App\Modules\Circle\Services\CircleFirebaseBridge::class)
        ->publishPending(20);
    $this->info('Circle revision events published: '.$count);
})->purpose('Publish scoped revision invalidations to approved Firebase RTDB');

Schedule::command('orbit:circles:firebase-publish')->everyMinute()->withoutOverlapping();

/** Disabled until 30-day retention policy and controlled release are approved. */
Artisan::command('orbit:circles:retention-purge-due', function () {
    $count = app(\App\Modules\Circle\Services\CircleTemporaryLifecycle::class)
        ->purgeDue(25);
    $this->info('Eligible, legally unheld temporary archives purged: '.$count);
})->purpose('Triple-gated daily audited 30-day temporary Circle retention');

Schedule::command('orbit:circles:retention-purge-due')->dailyAt('03:15')
    ->withoutOverlapping();


/**
 * M6 private media worker. Runs locally without Firebase.
 * Retention purges remove ciphertext objects only after verified policy deadlines.
 */
Artisan::command('orbit:media:process', function () {
    $result = app(\App\Modules\Media\Services\MediaLifecycleWorker::class)->run(15);
    $this->info('M6 media lifecycle: '.json_encode($result));
})->purpose('Verify ciphertext uploads, expire sessions and safely purge deleted/expired media');

Schedule::command('orbit:media:process')->everyFiveMinutes()->withoutOverlapping();

/** M7: local-only expiry + retention staging; no Firebase or push delivery. */
Artisan::command('orbit:moments:process', function () {
    $result=app(\App\Modules\Moments\Services\MomentLifecycleWorker::class)->run(30);
    $this->info('M7 Moment lifecycle: '.json_encode($result));
})->purpose('Expire private Moment views and queue legally unheld encrypted retention purges');
Schedule::command('orbit:moments:process')->hourly()->withoutOverlapping();


/**
 * M7 in-app HTTPS notification projection. Never transmits a push or marks a
 * mobile device delivered. Scope is reevaluated when its owner next polls.
 */
Artisan::command('orbit:moments:notifications', function () {
    $result=app(\App\Modules\Moments\Services\MomentNotificationOutboxWorker::class)->run(30);
    $this->info('M7 private notification inbox: '.json_encode($result));
})->purpose('Project opted-in, authorized Moment events into private HTTPS notices');
Schedule::command('orbit:moments:notifications')->everyFiveMinutes()->withoutOverlapping();

/** Prepared FCM sender; OFF by default. No Firebase call before client setup. */
Artisan::command('orbit:moments:push-send', function () {
    $stats=app(\App\Modules\Moments\Services\MomentPushDeliveryWorker::class)->run(30);
    $this->info('M7 FCM dispatch: '.json_encode($stats));
})->purpose('Deliver generic opted-in Moment notices only when FCM is configured');
Schedule::command('orbit:moments:push-send')->everyFiveMinutes()->withoutOverlapping();

/** M13 encrypted envelope retention: ciphertext only; no plaintext or keys. */
Artisan::command('orbit:messaging:prune', function () {
    if(!app(\App\Modules\Messaging\Services\MessagingConversationService::class)
        ->ready()){
        $this->info('Encrypted messaging retention: schema not provisioned.');
        return;
    }
    $count=0;
    for($batch=0;$batch<20;$batch++){
        $n=app(\App\Modules\Messaging\Services\MessagingEnvelopeService::class)->prune();
        $count+=$n;
        if($n<500)break;
    }
    $this->info('Expired ciphertext envelopes purged: '.$count);
    $groupCount=0;
    for($batch=0;$batch<20;$batch++){
        $n=app(\App\Modules\Messaging\Services\MessagingSenderKeyService::class)->prune();
        $groupCount+=$n;
        if($n<500)break;
    }
    $this->info('Expired opaque sender-key distribution packets purged: '.$groupCount);
})->purpose('Purge expired encrypted messaging envelopes within retention bounds');
Schedule::command('orbit:messaging:prune')->dailyAt('03:35')->withoutOverlapping();
// Remove expired transfer ciphertext while retaining bounded redaction routing
// metadata until the original message's own retention job removes it.
Artisan::command('orbit:messaging:prune-history-transfer',function(){
    if(!\Illuminate\Support\Facades\Schema::hasTable('messaging_history_transfers'))return;
    $ids=\Illuminate\Support\Facades\DB::table('messaging_history_transfers')
        ->whereNotNull('ciphertext_b64')->where('expires_at','<=',now())->limit(1000)->pluck('id');
    \Illuminate\Support\Facades\DB::table('messaging_history_transfers')->whereIn('id',$ids)->update([
        'ciphertext_b64'=>null,'salt_b64'=>null,'nonce_b64'=>null,'mac_b64'=>null,'updated_at'=>now()]);
});
Schedule::command('orbit:messaging:prune-history-transfer')->hourly()->withoutOverlapping();


// M15: Plan changes and due reminders; no Firebase requirement.
Artisan::command('orbit:plans:dispatch', function () {
    $stats=app(\App\Modules\Plans\Services\PlanReminderWorker::class)
        ->run((int)config('orbit_plans.worker_batch',40));
    $this->info('Plan notice projection: '.json_encode($stats));
})->purpose('Project authorized Plan notices and due in-app reminders');
Schedule::command('orbit:plans:dispatch')->everyMinute()->withoutOverlapping();

// M14 private inbox projection and MariaDB-backed push delivery. Provider
// transport remains inactive until release gate + real FCM/APNs credentials.
Artisan::command('orbit:notifications:project', function () {
    $result=app(\App\Modules\Notifications\Services\NotificationProjector::class)->run(75);
    $this->info('Private notification projection: '.json_encode($result));
})->purpose('Project permitted existing module events into the private notification inbox');
Schedule::command('orbit:notifications:project')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('orbit:notifications:dispatch', function () {
    $result=app(\App\Modules\Notifications\Services\NotificationDeliveryWorker::class)->run(40);
    $this->info('Notification push delivery: '.json_encode($result));
})->purpose('Send generic notification invalidations using approved device-scoped FCM');
Schedule::command('orbit:notifications:dispatch')->everyMinute()->withoutOverlapping();

Artisan::command('orbit:notifications:expire', function () {
    $service=app(\App\Modules\Notifications\Services\NotificationService::class);
    $invalidated=$service->invalidateExpired(500);
    $purged=$service->purgeInvalidated(500);
    $this->info('Notification expiry: '.json_encode([
        'invalidated'=>$invalidated,'purged'=>$purged,
    ]));
})->purpose('Hide notices beyond approved retention without purging M7 legacy source');
Schedule::command('orbit:notifications:expire')->hourly()->withoutOverlapping();

// Revoke encrypted push registrations when trust, session, account status or
// global push preference changes. Runs with Firebase disabled as well.
Artisan::command('orbit:notifications:devices-reconcile',function () {
    $result=app(\App\Modules\Notifications\Services\NotificationDeviceBridge::class)
        ->reconcile(100);
    $this->info('Push device registration reconciliation: '.json_encode($result));
})->purpose('Disable stale or untrusted M14 push registrations');
Schedule::command('orbit:notifications:devices-reconcile')
    ->everyFiveMinutes()->withoutOverlapping();

// Account-security email is OFF by default and never a social/marketing route.
Artisan::command('orbit:notifications:security-mail',function () {
    $stats=app(\App\Modules\Notifications\Services\NotificationSecurityEmailDeliveryWorker::class)
        ->run(30);
    $this->info('Verified security email: '.json_encode($stats));
})->purpose('Deliver approved generic account-security notices by verified mailer');
Schedule::command('orbit:notifications:security-mail')
    ->everyMinute()->withoutOverlapping();


// M16: private in-app SOS remains available without the optional push provider.
// Only true provider acceptance is recorded; emergency-service calling is not integrated.
Artisan::command('orbit:sos:dispatch', function () {
    $stats=app(\App\Modules\Safety\Services\SosDeliveryWorker::class)->run(40);
    $this->info('SOS delivery and escalation: '.json_encode($stats));
})->purpose('Revalidate SOS responders, escalate and attempt permitted privacy-safe push');
Schedule::command('orbit:sos:dispatch')->everyMinute()->withoutOverlapping();


/**
 * M17 indexes existing M7 Moment and M13 encrypted-message report metadata.
 * It does NOT access user-volunteered evidence, copy ciphertext or enact
 * sanctions. Safe to run with enforcement disabled.
 */
Artisan::command('orbit:moderation:sync',function(){
    $service=app(\App\Modules\Moderation\Services\ModerationService::class);
    if(!$service->installed()){
        $this->info('M17 moderation: migration not provisioned.');
        return;
    }
    $this->info('Moderation report indexing: '.json_encode($service->syncSources(40)));
})->purpose('Idempotently index existing private report references for moderation');
Schedule::command('orbit:moderation:sync')->everyFiveMinutes()->withoutOverlapping();


// Stage 4 on-demand integrity check. Never scheduled into the write path.
// A green sample is not an external immutable backup or legal hold proof.
Artisan::command('orbit:moderation:audit-verify',function(){
    $service=app(\App\Modules\Moderation\Services\ModerationService::class);
    if(!$service->installed()){
        $this->error('M17 moderation migration is not installed.');
        return 1;
    }
    $result=$service->verifyAuditChains(500);
    $this->line('Bounded moderation audit integrity: '.json_encode($result));
    if($result['invalid_cases']>0){
        $this->error('Audit mismatch: stop release and investigate.');
        return 1;
    }
    return 0;
})->purpose('Read-only, bounded verification of signed moderation case history');


/**
 * M18 social activity source-pointer index. No media, audience or plaintext.
 * If the schema is not migrated or Activity disabled, this is a no-op.
 */
Artisan::command('orbit:activity:project', function () {
    $result=app(\App\Modules\Activity\Services\ActivityProjector::class)->run(60);
    $this->info('M18 private Activity pointers: '.json_encode($result));
})->purpose('Idempotently index source-authorized Moments and Check-Ins for Activity');
Schedule::command('orbit:activity:project')->everyFiveMinutes()->withoutOverlapping();


// Only short-lived Relay metadata. Does not delete source messages.
Artisan::command('orbit:relay:prune',function(){
    $this->info('Relay metadata retention: '.json_encode(app(\App\Modules\Relay\Services\RelayMetrics::class)->prune()));
})->purpose('Prune bounded expired Relay metadata and old aggregate counters');
Schedule::command('orbit:relay:prune')->hourly()->withoutOverlapping();


// M19 sandbox reconciliation. No-op while billing is disabled.
Artisan::command('orbit:billing:reconcile',function(){
    $this->info('Billing reconciliation: '.json_encode(app(\App\Modules\Billing\Services\BillingService::class)->work(20)));
})->purpose('Reconcile verified sandbox subscriptions and durable provider events');
Schedule::command('orbit:billing:reconcile')->everyFiveMinutes()->withoutOverlapping();


Artisan::command('orbit:realtime:publish', function () {
    app(\App\Modules\Realtime\Services\RealtimeRecovery::class)->processProbe();
    app(\App\Modules\Realtime\Services\RealtimeAuthCleanup::class)->process();
    app(\App\Modules\Realtime\Services\RealtimeExpiryWorker::class)->run();
    $this->info('Realtime jobs attempted: '.app(\App\Modules\Realtime\Services\RealtimeSessions::class)->process());
});
Schedule::command('orbit:realtime:publish')->everyMinute()->withoutOverlapping();
Artisan::command('orbit:realtime:prune', function () {
    app(\App\Modules\Realtime\Services\RealtimeSessions::class)->pruneEphemeral();
});
Schedule::command('orbit:realtime:prune')->everyMinute()->withoutOverlapping();


// M20: calendar reconciliation only; never enables global delivery or placements.
Artisan::command('orbit:advertising:campaigns', function () {
    $count=app(\App\Modules\Advertising\Services\AdvertisingCampaignLifecycle::class)->run();
    $this->info('Advertising campaign calendar transitions: '.$count);
})->purpose('Activate due scheduled campaigns and complete expired campaigns');
Schedule::command('orbit:advertising:campaigns')->everyMinute()->withoutOverlapping();
