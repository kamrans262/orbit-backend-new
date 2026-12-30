<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Config\Http\Controllers\ConfigBootstrapController;
use App\Modules\Identity\Http\Controllers\IdentityController;
use App\Modules\Profile\Http\Controllers\ProfileSettingsController;
use App\Modules\Identity\Http\Middleware\AuthenticateOrbitToken;
use App\Modules\Social\Http\Controllers\SocialGraphController;
use App\Modules\Social\Http\Controllers\SocialContactController;
use App\Modules\Social\Http\Controllers\SocialInviteController;
use App\Modules\Circle\Http\Controllers\CircleController;
use App\Modules\Circle\Http\Middleware\EnsureCircleM5Enabled;
use App\Modules\Circle\Http\Middleware\CircleCodeThrottle;
use App\Modules\Media\Http\Controllers\MediaController;
use App\Modules\Moments\Http\Controllers\MomentController;
use App\Modules\Moments\Http\Controllers\MomentInteractionController;
use App\Modules\Moments\Http\Controllers\MomentLifecycleController;
use App\Modules\Moments\Http\Controllers\MomentNotificationController;
use App\Modules\Moments\Http\Controllers\MomentPushDeviceController;
use App\Modules\Dashboard\Http\Controllers\DashboardSummaryController;
use App\Modules\Presence\Http\Controllers\PresenceController;
use App\Modules\Presence\Http\Controllers\PresenceGatewayController;
use App\Modules\Location\Http\Controllers\LocationController;
use App\Modules\Location\Http\Controllers\LocationRealtimeController;
use App\Modules\Ping\Http\Controllers\PingController;
use App\Modules\Ping\Http\Controllers\PingCircleConsentController;
use App\Modules\Ping\Http\Middleware\PingOperationalTelemetry;
use App\Modules\CheckIn\Http\Controllers\CheckInController;
use App\Modules\CheckIn\Http\Controllers\CheckInCircleConsentController;
use App\Modules\CheckIn\Http\Middleware\CheckInOperationalTelemetry;
use App\Modules\Messaging\Http\Controllers\MessagingController;
use App\Modules\Messaging\Http\Controllers\MessagingCircleConsentController;
use App\Modules\Messaging\Http\Middleware\MessagingOperationalTelemetry;
use App\Modules\Notifications\Http\Controllers\NotificationController;
use App\Modules\Plans\Http\Controllers\PlanController;
use App\Modules\Safety\Http\Controllers\SosController;
use App\Modules\Activity\Http\Controllers\ActivityController;
use App\Modules\Advertising\Http\Controllers\AdvertisingController;
use App\Modules\Moderation\Http\Controllers\ModerationController;

Route::prefix('v1')->group(function (): void {
    Route::post('/billing/webhooks/apple',[\App\Modules\Billing\Http\Controllers\BillingController::class,'apple'])->middleware('throttle:60,1');
    Route::post('/billing/webhooks/google',[\App\Modules\Billing\Http\Controllers\BillingController::class,'google'])->middleware('throttle:60,1');
    // M1 mobile configuration: public rollout hints, not an authorization source.
    Route::get('/config/bootstrap', ConfigBootstrapController::class)->middleware('throttle:60,1');

    // Never expose OTP codes or verification-provider credentials to consumers.
    Route::post('/auth/otp/request', [IdentityController::class, 'requestOtp'])->middleware('throttle:20,1');
    Route::post('/auth/password/otp/request', [IdentityController::class, 'requestPasswordOtp'])->middleware('throttle:8,1');
    Route::post('/auth/password/reset/request', [IdentityController::class, 'requestPasswordReset'])->middleware('throttle:8,1');
    Route::post('/auth/password/reset/confirm', [IdentityController::class, 'confirmPasswordReset'])->middleware('throttle:10,1');
    Route::post('/auth/google', [\App\Modules\Identity\Http\Controllers\GoogleIdentityController::class,'login'])->middleware('throttle:10,1');
    Route::post('/auth/otp/verify', [IdentityController::class, 'verifyOtp'])->middleware('throttle:25,1');
    Route::post('/auth/refresh', [IdentityController::class, 'refresh'])->middleware('throttle:30,1');
    // Internal gateway: secret-authenticated, session ticket revalidation per event.
    Route::post('/location/realtime/introspect', [LocationRealtimeController::class,'introspect'])
        ->middleware('throttle:240,1');
    Route::post('/presence/realtime/introspect', [PresenceGatewayController::class,'introspect'])
        ->middleware('throttle:240,1');
    Route::post('/presence/realtime/inbound', [PresenceGatewayController::class,'inbound'])
        ->middleware('throttle:120,1');

    Route::middleware([AuthenticateOrbitToken::class, 'throttle:orbit-authenticated'])->group(function (): void {
        Route::post('/realtime/bootstrap',\App\Modules\Realtime\Http\Controllers\RealtimeBootstrapController::class)->middleware('throttle:orbit-route-12');
        Route::post('/realtime/disconnect',[\App\Modules\Realtime\Http\Controllers\RealtimeBootstrapController::class,'disconnect'])->middleware('throttle:orbit-route-12');

        $billing=\App\Modules\Billing\Http\Controllers\BillingController::class;
        Route::get('/billing/catalog',[$billing,'catalog'])->middleware('throttle:orbit-route-30');
        Route::get('/billing/entitlement',[$billing,'entitlement'])->middleware('throttle:orbit-route-30');
        Route::post('/billing/purchase-context',[$billing,'context'])->middleware('throttle:orbit-route-6');
        Route::post('/billing/verify',[$billing,'verify'])->middleware('throttle:orbit-route-10');
        Route::prefix('relay')->group(function (): void {
            $controller=\App\Modules\Relay\Http\Controllers\RelayController::class;
            Route::get('/capabilities',[$controller,'capabilities'])->middleware(\App\Modules\Relay\Http\Middleware\RelayRateLimit::class.':capabilities');
            Route::post('/leases',[$controller,'leases'])->middleware(\App\Modules\Relay\Http\Middleware\RelayRateLimit::class.':leases');
            Route::post('/leases/{lease}/revoke',[$controller,'revoke'])->whereUuid('lease')->middleware(\App\Modules\Relay\Http\Middleware\RelayRateLimit::class.':revoke');
            Route::post('/reconcile',[$controller,'reconcile'])->middleware(\App\Modules\Relay\Http\Middleware\RelayRateLimit::class.':reconcile');
            Route::get('/sync',[$controller,'sync'])->middleware(\App\Modules\Relay\Http\Middleware\RelayRateLimit::class.':sync');
        });

        // M20: first-party sponsored placements. Always disabled without
        // explicit content, privacy and frequency approvals.
        Route::get('/ads/capabilities',[AdvertisingController::class,'capabilities'])
            ->middleware('throttle:orbit-route-20');
        Route::post('/ads/decisions',[AdvertisingController::class,'decide'])
            ->middleware('throttle:orbit-route-30');
        Route::get('/ads/map-pins',[AdvertisingController::class,'mapPins'])
            ->middleware('throttle:orbit-route-20');
        Route::post('/ads/measurements',[AdvertisingController::class,'measure'])
            ->middleware('throttle:orbit-route-60');
        Route::get('/ads/creatives/{creative}/asset',[AdvertisingController::class,'asset'])
            ->whereUuid('creative')->middleware('throttle:orbit-route-60')
            ->name('orbit.api.ads.asset');

        // M18: private, source-authorized activity pointers; never the M14 inbox.
        Route::get('/activity/capabilities',[ActivityController::class,'capabilities'])
            ->middleware('throttle:orbit-route-30');
        Route::get('/activity/feed',[ActivityController::class,'index'])
            ->middleware('throttle:orbit-route-40');
        Route::get('/activity/changes',[ActivityController::class,'changes'])
            ->middleware('throttle:orbit-route-30');
        Route::get('/activity/items/{activity}',[ActivityController::class,'show'])
            ->whereUuid('activity')->middleware('throttle:orbit-route-40');

        // M17: M4/M7/M13 report endpoints remain unchanged. Account reporting
        // and appeal receipts are scoped to a trusted, authenticated device.
        Route::get('/moderation/capabilities',[ModerationController::class,'capabilities'])
            ->middleware('throttle:orbit-route-30');
        Route::post('/moderation/reports',[ModerationController::class,'submit'])
            ->middleware('throttle:orbit-route-30');
        Route::get('/me/moderation/reports',[ModerationController::class,'reports'])
            ->middleware('throttle:orbit-route-30');
        Route::get('/moderation/reports/{report}',[ModerationController::class,'report'])
            ->whereUuid('report')->middleware('throttle:orbit-route-30');
        Route::get('/me/moderation/actions',[ModerationController::class,'actions'])
            ->middleware('throttle:orbit-route-30');
        Route::post('/moderation/actions/{action}/appeals',[ModerationController::class,'appeal'])
            ->whereUuid('action')->middleware('throttle:orbit-route-15');
        Route::get('/me/moderation/appeals',[ModerationController::class,'appeals'])
            ->middleware('throttle:orbit-route-30');

        // M16: SOS remains free. Never report an alert delivered at HTTP acceptance.
        Route::get('/sos/capabilities',[SosController::class,'capabilities'])->middleware('throttle:orbit-route-40');
        Route::get('/sos/incidents',[SosController::class,'index'])->middleware('throttle:orbit-route-30');
        // Emergency initiation intentionally has no additional hard throttle; the
        // trusted-device session is still governed by the shared auth middleware.
        Route::post('/sos/incidents',[SosController::class,'store']);
        Route::get('/sos/incidents/{incident}',[SosController::class,'show'])
            ->whereUuid('incident')->middleware('throttle:orbit-route-40');
        Route::get('/sos/incidents/{incident}/location',[SosController::class,'location'])
            ->whereUuid('incident')->middleware('throttle:orbit-route-30');
        Route::post('/sos/incidents/{incident}/acknowledge',[SosController::class,'acknowledge'])
            ->whereUuid('incident')->middleware('throttle:orbit-route-30');
        Route::post('/sos/incidents/{incident}/cancel',[SosController::class,'cancel'])
            ->whereUuid('incident')->middleware('throttle:orbit-route-30');
        Route::post('/sos/incidents/{incident}/resolve',[SosController::class,'resolve'])
            ->whereUuid('incident')->middleware('throttle:orbit-route-30');
        Route::get('/sos/trusted-contacts',[SosController::class,'contacts'])
            ->middleware('throttle:orbit-route-30');
        Route::post('/sos/trusted-contacts',[SosController::class,'requestContact'])
            ->middleware('throttle:orbit-route-20');
        Route::post('/sos/trusted-contacts/{contact}/decision',[SosController::class,'decideContact'])
            ->whereUuid('contact')->middleware('throttle:orbit-route-20');
        Route::delete('/sos/trusted-contacts/{contact}',[SosController::class,'removeContact'])
            ->whereUuid('contact')->middleware('throttle:orbit-route-20');

        // M15: private Plans under the existing M2 trusted-device boundary.
        Route::get('/plans/discover',[PlanController::class,'discover'])->middleware('throttle:orbit-route-20');
        Route::post('/plans/{plan}/join-public',[PlanController::class,'joinPublic'])->whereUuid('plan')->middleware('throttle:orbit-route-10');
        Route::get('/plans',[PlanController::class,'index'])->middleware('throttle:orbit-route-40');
        Route::post('/plans',[PlanController::class,'store'])->middleware('throttle:orbit-route-10');
        Route::get('/plans/{plan}',[PlanController::class,'show'])->whereUuid('plan')->middleware('throttle:orbit-route-60');
        Route::patch('/plans/{plan}',[PlanController::class,'update'])->whereUuid('plan')->middleware('throttle:orbit-route-15');
        Route::post('/plans/{plan}/cancel',[PlanController::class,'cancel'])->whereUuid('plan')->middleware('throttle:orbit-route-10');
        Route::post('/plans/{plan}/rsvp',[PlanController::class,'rsvp'])->whereUuid('plan')->middleware('throttle:orbit-route-30');
        Route::post('/plans/{plan}/leave',[PlanController::class,'leave'])->whereUuid('plan')->middleware('throttle:orbit-route-20');
        Route::get('/plans/{plan}/participants',[PlanController::class,'participants'])->whereUuid('plan')->middleware('throttle:orbit-route-30');
        Route::get('/me/plans/reminder-preferences',[PlanController::class,'preferences'])->middleware('throttle:orbit-route-20');
        Route::put('/me/plans/reminder-preferences',[PlanController::class,'savePreferences'])->middleware('throttle:orbit-route-15');
        // M14: trusted-device owner inbox; in-app HTTPS works with Firebase OFF.
        Route::get('/me/notifications',[NotificationController::class,'index'])->middleware('throttle:orbit-route-30');
        Route::get('/me/notifications/unread',[NotificationController::class,'unread'])->middleware('throttle:orbit-route-25');
        Route::get('/me/notifications/category-preferences',
            [NotificationController::class,'categoryPreferences'])->middleware('throttle:orbit-route-20');
        Route::put('/me/notifications/category-preferences/{category}',
            [NotificationController::class,'setCategoryPreference'])
            ->whereIn('category',['messages','friends'])->middleware('throttle:orbit-route-12');
        Route::get('/me/notifications/context-mutes',[NotificationController::class,'contextMutes'])
            ->middleware('throttle:orbit-route-20');
        Route::put('/me/notifications/context-mutes/{category}/{contextType}/{contextId}',
            [NotificationController::class,'setContextMute'])
            ->whereUuid('contextId')->middleware('throttle:orbit-route-15');
        Route::post('/me/notifications/read-all',[NotificationController::class,'readAll'])->middleware('throttle:orbit-route-15');
        Route::post('/me/notifications/{notice}/read',[NotificationController::class,'read'])
            ->whereUuid('notice')->middleware('throttle:orbit-route-40');
        Route::get('/me/notifications/push-bootstrap',[NotificationController::class,'bootstrap'])
            ->middleware('throttle:orbit-route-12');
        Route::post('/me/notifications/push-devices',[NotificationController::class,'registerDevice'])
            ->middleware('throttle:orbit-route-8');
        Route::delete('/me/notifications/push-devices/current',[NotificationController::class,'unregisterDevice'])
            ->middleware('throttle:orbit-route-8');
        // Encrypted per-device messaging: all payloads are ciphertext only.
        // No fake realtime, plaintext transport or universal Circle membership grant.
        $backup=\App\Modules\Backup\Http\Controllers\BackupController::class;
        Route::get('/me/backup/media-keys',[$backup,'mediaKeys'])->middleware('throttle:orbit-route-30');
        Route::post('/me/backup/request',[$backup,'requestCode'])->middleware('throttle:orbit-route-8');
        Route::post('/me/backup/verify',[$backup,'verifyCode'])->middleware('throttle:orbit-route-12');
        Route::post('/me/backup/restore-media',[$backup,'restoreMedia'])->middleware('throttle:orbit-route-40');
        Route::post('/me/backup/restore-messages',[$backup,'restoreMessages'])->middleware('throttle:orbit-route-40');
        Route::get('/messaging/capabilities',[MessagingController::class,'capabilities']);
        Route::get('/me/messaging/devices',[MessagingController::class,'myDevices']);
        Route::post('/me/messaging/keys',[MessagingController::class,'registerKeys'])
            ->middleware('throttle:orbit-route-12');
        Route::get('/messaging/keys/{recipient}',[MessagingController::class,'discoverKeys'])
            ->whereUuid('recipient')->middleware('throttle:orbit-route-40');
        Route::get('/conversations',[MessagingController::class,'listing'])
            ->middleware(MessagingOperationalTelemetry::class);
        Route::post('/conversations/direct',[MessagingController::class,'openDirect'])
            ->middleware(['throttle:orbit-route-20',MessagingOperationalTelemetry::class]);
        Route::get('/conversations/{conversation}/envelopes',[MessagingController::class,'envelopes'])
            ->whereUuid('conversation')->middleware(MessagingOperationalTelemetry::class);
        Route::post('/conversations/{conversation}/envelopes',[MessagingController::class,'send'])
            ->whereUuid('conversation')->middleware(['throttle:orbit-route-140',MessagingOperationalTelemetry::class]);
        Route::get('/conversations/{conversation}/sent/{clientId}',
            [MessagingController::class,'publishedClientId'])
            ->whereUuid('conversation')->whereUuid('clientId')
            ->middleware('throttle:orbit-route-40');
        // Current-epoch per-device Circle sender-key packets. Routing only:
        // trusted devices and consented membership are rechecked on every call.
        Route::get('/conversations/{conversation}/sender-keys',
            [MessagingController::class,'senderKeyInbox'])
            ->whereUuid('conversation')->middleware('throttle:orbit-route-40');
        Route::post('/conversations/{conversation}/sender-keys',
            [MessagingController::class,'distributeSenderKey'])
            ->whereUuid('conversation')
            ->middleware(['throttle:orbit-route-20',MessagingOperationalTelemetry::class]);
        Route::post('/conversations/{conversation}/typing',[MessagingController::class,'typing'])
            ->whereUuid('conversation')->middleware('throttle:orbit-route-60');
        Route::get('/conversations/{conversation}/typing',[MessagingController::class,'currentTyping'])
            ->whereUuid('conversation')->middleware('throttle:orbit-route-60');
        Route::post('/conversations/{conversation}/sync',[MessagingController::class,'sync'])
            ->whereUuid('conversation')->middleware('throttle:orbit-route-50');
        Route::post('/conversations/{conversation}/envelopes/{envelope}/delivered',
            [MessagingController::class,'delivered'])->whereUuid('conversation')
            ->whereUuid('envelope')->middleware('throttle:orbit-route-90');
        Route::post('/conversations/{conversation}/envelopes/{envelope}/read',
            [MessagingController::class,'read'])->whereUuid('conversation')
            ->whereUuid('envelope')->middleware('throttle:orbit-route-90');
        Route::post('/conversations/{conversation}/receipts/delivered',
            [MessagingController::class,'deliveredReceipt'])->whereUuid('conversation');
        Route::post('/conversations/{conversation}/receipts/read',
            [MessagingController::class,'readReceipt'])->whereUuid('conversation');
        Route::get('/conversations/{conversation}/messages/{message}/receipts',
            [MessagingController::class,'receipts'])->whereUuid('conversation')->whereUuid('message');
        Route::delete('/conversations/{conversation}/messages/{message}',
            [MessagingController::class,'redact'])->whereUuid('conversation')->whereUuid('message');
        Route::post('/conversations/{conversation}/leave',[MessagingController::class,'leave'])
            ->whereUuid('conversation');
        Route::put('/conversations/{conversation}/preferences',[MessagingController::class,'preferences'])
            ->whereUuid('conversation');
        Route::post('/conversations/{conversation}/reports',[MessagingController::class,'report'])
            ->whereUuid('conversation');
        Route::put('/me/messaging/circles/{circle}/typing',
            [MessagingController::class,'circleTyping'])->whereUuid('circle');
        Route::get('/me/messaging/circles/{circle}/consent',
            [MessagingCircleConsentController::class,'show'])->whereUuid('circle');
        Route::put('/me/messaging/circles/{circle}/consent',
            [MessagingCircleConsentController::class,'update'])->whereUuid('circle');
        Route::get('/circles/{circle}/messages/conversation',
            [MessagingController::class,'circle'])->whereUuid('circle');
        Route::get('/circles/{circle}/messages',[MessagingController::class,'circleEnvelopes'])
            ->whereUuid('circle')->middleware(MessagingOperationalTelemetry::class);
        Route::post('/circles/{circle}/messages',[MessagingController::class,'circleSend'])
            ->whereUuid('circle')->middleware([MessagingOperationalTelemetry::class,'throttle:orbit-route-140']);

        // Check-In: private, device-bound publication and authorized reading.
        Route::get('/check-ins/capabilities', [CheckInController::class,'capabilities']);
        Route::get('/check-ins/feed', [CheckInController::class,'feed'])
            ->middleware(CheckInOperationalTelemetry::class);
        Route::get('/check-ins/mine', [CheckInController::class,'mine'])
            ->middleware(CheckInOperationalTelemetry::class);
        Route::post('/check-ins', [CheckInController::class,'publish'])
            ->middleware([CheckInOperationalTelemetry::class,'throttle:orbit-route-30']);
        Route::get('/check-ins/{checkin}', [CheckInController::class,'detail'])
            ->whereUuid('checkin')->middleware(CheckInOperationalTelemetry::class);
        Route::put('/check-ins/{checkin}/audience', [CheckInController::class,'audience'])
            ->whereUuid('checkin')->middleware(CheckInOperationalTelemetry::class);
        Route::patch('/check-ins/{checkin}', [CheckInController::class,'expiry'])
            ->whereUuid('checkin')->middleware(CheckInOperationalTelemetry::class);
        Route::delete('/check-ins/{checkin}', [CheckInController::class,'withdraw'])
            ->whereUuid('checkin')->middleware(CheckInOperationalTelemetry::class);
        Route::get('/me/check-ins/circles/{circle}/consent',
            [CheckInCircleConsentController::class,'show'])->whereUuid('circle');
        Route::put('/me/check-ins/circles/{circle}/consent',
            [CheckInCircleConsentController::class,'update'])->whereUuid('circle');

        // Individual Circle Ping consent, never granted by membership alone.
        Route::get('/me/pings/circles/{circle}/consent', [PingCircleConsentController::class, 'show'])
            ->whereUuid('circle');
        Route::put('/me/pings/circles/{circle}/consent', [PingCircleConsentController::class, 'update'])
            ->whereUuid('circle');

        // Ping: durable, trusted-device HTTP delivery. No simulated push or receipts.
        Route::get('/pings/capabilities', [PingController::class, 'capabilities'])->middleware(PingOperationalTelemetry::class);
        Route::get('/pings/inbox', [PingController::class, 'inbox'])->middleware(PingOperationalTelemetry::class);
        Route::get('/pings/outbox', [PingController::class, 'outbox'])->middleware(PingOperationalTelemetry::class);
        Route::post('/pings', [PingController::class, 'send'])->middleware(PingOperationalTelemetry::class);
        Route::get('/pings/{ping}', [PingController::class, 'detail'])->whereUuid('ping')->middleware(PingOperationalTelemetry::class);
        Route::post('/pings/{ping}/delivered', [PingController::class, 'delivered'])->whereUuid('ping')->middleware(PingOperationalTelemetry::class);
        Route::post('/pings/{ping}/seen', [PingController::class, 'seen'])->whereUuid('ping')->middleware(PingOperationalTelemetry::class);
        Route::post('/pings/{ping}/respond', [PingController::class, 'respond'])->whereUuid('ping')->middleware(PingOperationalTelemetry::class);

        // M10: private location sharing; all routes require trusted device tokens.
        // Only a separately verified WSS gateway can activate location invalidations.
        Route::get('/location/capabilities',[LocationController::class,'capabilities'])->middleware('throttle:orbit-route-30');
        Route::post('/location/realtime/ticket',[LocationRealtimeController::class,'ticket'])
            ->middleware('throttle:orbit-route-20');
        Route::get('/location/map',[LocationController::class,'map'])->middleware('throttle:orbit-route-30');
        Route::post('/people/nearby',[LocationController::class,'nearby'])->middleware('throttle:orbit-route-4');
        Route::get('/me/location/shares',[LocationController::class,'shares'])->middleware('throttle:orbit-route-30');
        Route::post('/me/location/shares',[LocationController::class,'createShare'])->middleware('throttle:orbit-route-10');
        Route::post('/me/location/chat-snapshot',[LocationController::class,'createChatSnapshot'])->middleware('throttle:orbit-route-10');
        Route::delete('/me/location/shares',[LocationController::class,'stopAll'])->middleware('throttle:orbit-route-15');
        Route::post('/me/location/shares/{share}/avatar-grant',[LocationController::class,'attachAvatar'])
            ->whereUuid('share')->middleware('throttle:orbit-route-10');
        Route::delete('/me/location/shares/{share}',[LocationController::class,'revokeShare'])
            ->whereUuid('share')->middleware('throttle:orbit-route-20');
        Route::post('/me/location/samples',[LocationController::class,'sample'])->middleware('throttle:orbit-route-45');

        // M9: trusted-device ephemeral presence. No realtime/polling shortcut.
        Route::post('/presence/heartbeat', [PresenceController::class,'heartbeat'])->middleware('throttle:orbit-route-30');
        Route::post('/presence/realtime/ticket', [PresenceGatewayController::class,'ticket'])
            ->middleware('throttle:orbit-route-20');
        Route::post('/presence/disconnect', [PresenceController::class,'disconnect'])->middleware('throttle:orbit-route-20');
        Route::post('/circles/{circle}/typing', [PresenceController::class,'typing'])
            ->whereUuid('circle')->middleware('throttle:orbit-route-25');
        Route::get('/me/presence/settings', [PresenceController::class,'settings'])->middleware('throttle:orbit-route-20');
        Route::put('/me/presence/circles/{circle}', [PresenceController::class,'circleSettings'])
            ->whereUuid('circle')->middleware('throttle:orbit-route-12');
        Route::get('/circles/{circle}/presence', [PresenceController::class,'circle'])
            ->whereUuid('circle')->middleware('throttle:orbit-route-30');

        // M8: private viewer-scoped Home aggregation. Never public/cacheable.
        Route::get('/dashboard/summary', [DashboardSummaryController::class,'summary'])
            ->middleware('throttle:orbit-route-45');
        Route::post('/me/dashboard/cards/{key}/dismiss', [DashboardSummaryController::class,'dismiss'])
            ->where('key','[a-z_]{1,64}')->middleware('throttle:orbit-route-20');
        Route::put('/me/dashboard/preferences', [DashboardSummaryController::class,'preferences'])
            ->middleware('throttle:orbit-route-15');
        Route::middleware(EnsureCircleM5Enabled::class)->group(function (): void {
        // M5 private Circles: no public directory, no passive membership consent.
        Route::get('/me/circles/primary', [CircleController::class, 'primary']);
        Route::put('/me/circles/primary', [CircleController::class, 'choosePrimary'])->middleware('throttle:orbit-route-15');
        Route::get('/circles/features', [CircleController::class, 'features']);
        Route::post('/circles/realtime/bootstrap', [CircleController::class, 'realtimeBootstrap'])
            ->middleware('throttle:orbit-route-6');
        Route::get('/circles/discover', [CircleController::class, 'discover'])->middleware('throttle:orbit-route-20');
        Route::post('/circles/{circle}/join-public', [CircleController::class, 'joinPublic'])->whereUuid('circle')->middleware('throttle:orbit-route-10');
        Route::get('/circles', [CircleController::class, 'listing']);
        Route::post('/circles', [CircleController::class, 'create'])->middleware('throttle:orbit-route-10');
        Route::get('/circles/archived', [CircleController::class, 'archived']);
        Route::get('/circles/invites/incoming', [CircleController::class, 'incoming']);
        Route::post('/circles/invites/code/preview', [CircleController::class, 'previewCode'])->middleware(CircleCodeThrottle::class.':orbit-circle-code-preview');
        Route::post('/circles/invites/code/redeem', [CircleController::class, 'redeemCode'])->middleware(CircleCodeThrottle::class.':orbit-circle-code-redeem');
        Route::post('/circles/invites/{invite}/accept', [CircleController::class, 'accept'])->whereUuid('invite')->middleware('throttle:orbit-route-20');
        Route::post('/circles/invites/{invite}/decline', [CircleController::class, 'decline'])->whereUuid('invite')->middleware('throttle:orbit-route-20');
        Route::get('/circles/{circle}', [CircleController::class, 'detail'])->whereUuid('circle');
        Route::patch('/circles/{circle}', [CircleController::class, 'update'])->whereUuid('circle')->middleware('throttle:orbit-route-20');
        Route::get('/circles/{circle}/members', [CircleController::class, 'members'])->whereUuid('circle');
        Route::post('/circles/{circle}/leave', [CircleController::class, 'leave'])->whereUuid('circle')->middleware('throttle:orbit-route-20');
        Route::post('/circles/{circle}/ownership-transfer', [CircleController::class, 'transfer'])->whereUuid('circle')->middleware('throttle:orbit-route-5');
        Route::post('/circles/{circle}/archive', [CircleController::class, 'archive'])->whereUuid('circle')->middleware('throttle:orbit-route-5');
        Route::post('/circles/{circle}/restore', [CircleController::class, 'restore'])->whereUuid('circle')->middleware('throttle:orbit-route-5');
        Route::delete('/circles/{circle}/members/{user}', [CircleController::class, 'remove'])->whereUuid('circle')->whereUuid('user')->middleware('throttle:orbit-route-20');
        Route::patch('/circles/{circle}/members/{user}', [CircleController::class, 'role'])->whereUuid('circle')->whereUuid('user')->middleware('throttle:orbit-route-20');
        Route::get('/circles/{circle}/invites', [CircleController::class, 'outgoing'])->whereUuid('circle');
        Route::post('/circles/{circle}/invites', [CircleController::class, 'invite'])->whereUuid('circle')->middleware('throttle:orbit-route-10');
        Route::delete('/circles/{circle}/invites/{invite}', [CircleController::class, 'revoke'])->whereUuid('circle')->whereUuid('invite')->middleware('throttle:orbit-route-20');
        Route::get('/circles/{circle}/onboarding-permissions', [\App\Modules\Circle\Http\Controllers\CircleOnboardingPermissionController::class,'show'])->whereUuid('circle')->middleware('throttle:orbit-route-40');
        Route::put('/circles/{circle}/onboarding-permissions', [\App\Modules\Circle\Http\Controllers\CircleOnboardingPermissionController::class,'update'])->whereUuid('circle')->middleware('throttle:orbit-route-20');
        Route::get('/circles/{circle}/permissions', [CircleController::class, 'permissions'])->whereUuid('circle');
        Route::patch('/circles/{circle}/permissions', [CircleController::class, 'revokePermission'])->whereUuid('circle')->middleware('throttle:orbit-route-20');
        }); // M5 feature gate
        // M6: media is private, authenticated and device-bound. No public asset routes.
        Route::post('/media/recipient-keys', [MediaController::class,'recipientKeys'])->middleware('throttle:orbit-route-30');
        Route::post('/media/uploads', [MediaController::class,'initiate'])->middleware('throttle:orbit-route-10');
        Route::get('/media/uploads/{upload}', [MediaController::class,'uploadStatus'])->whereUuid('upload');
        Route::post('/media/uploads/{upload}/parts', [MediaController::class,'part'])->whereUuid('upload')->middleware('throttle:orbit-route-120');
        Route::put('/media/uploads/{upload}/chunks/{part}', [MediaController::class,'localChunk'])->whereUuid('upload')->whereNumber('part')->middleware('throttle:orbit-route-120');
        Route::post('/media/uploads/{upload}/complete', [MediaController::class,'complete'])->whereUuid('upload')->middleware('throttle:orbit-route-10');
        Route::delete('/media/uploads/{upload}', [MediaController::class,'abort'])->whereUuid('upload')->middleware('throttle:orbit-route-20');
        Route::get('/media/{media}', [MediaController::class,'detail'])->whereUuid('media');
        Route::post('/media/{media}/variants/uploads', [MediaController::class,'initiateVariant'])->whereUuid('media')->middleware('throttle:orbit-route-10');
        Route::get('/media/{media}/ciphertext', [MediaController::class,'localCiphertext'])->whereUuid('media')->middleware('throttle:orbit-route-30');
        Route::post('/media/{media}/access', [MediaController::class,'access'])->whereUuid('media')->middleware('throttle:orbit-route-30');
        Route::get('/media/{media}/key-envelope', [MediaController::class,'keyEnvelope'])->whereUuid('media')->middleware('throttle:orbit-route-30');
        Route::get('/media/{media}/avatar-recipients',[MediaController::class,'avatarRecipients'])->whereUuid('media')->middleware('throttle:orbit-route-20');
        Route::post('/media/{media}/grants', [MediaController::class,'grant'])->whereUuid('media')->middleware('throttle:orbit-route-20');
        Route::delete('/media/{media}/grants/{grant}', [MediaController::class,'revoke'])->whereUuid('media')->whereUuid('grant')->middleware('throttle:orbit-route-20');
        Route::delete('/media/{media}', [MediaController::class,'delete'])->whereUuid('media')->middleware('throttle:orbit-route-10');

        // M7 private Moments: every route inherits verified Orbit device auth.
        // Fixed paths precede dynamic UUID routes.
        Route::get('/moments/public-capability',[MomentController::class,'publicCapability'])->middleware('throttle:orbit-route-20');
        Route::post('/moments', [MomentController::class,'publish'])->middleware('throttle:orbit-route-10');
        Route::get('/moments', [MomentController::class,'feed'])->middleware('throttle:orbit-route-45');
        Route::get('/moments/rail', [MomentController::class,'rail'])->middleware('throttle:orbit-route-45');
        Route::get('/moments/revisions', [MomentController::class,'revisions'])->middleware('throttle:orbit-route-40');
        Route::get('/me/moments/friend-sync', [\App\Modules\Moments\Http\Controllers\MomentFriendSyncController::class,'pending'])->middleware('throttle:orbit-route-20');
        Route::post('/moments/{moment}/friend-sync', [\App\Modules\Moments\Http\Controllers\MomentFriendSyncController::class,'add'])->whereUuid('moment')->middleware('throttle:orbit-route-20');
        Route::get('/moments/report-evidence-policy', [MomentInteractionController::class,'evidencePolicy'])->middleware('throttle:orbit-route-20');
        Route::get('/me/moments/notifications', [MomentNotificationController::class,'index'])->middleware('throttle:orbit-route-20');
        Route::get('/me/moments/notifications/muted-circles', [MomentNotificationController::class,'mutedCircles'])->middleware('throttle:orbit-route-20');
        Route::put('/me/moments/notifications/mute-circle/{circle}', [MomentNotificationController::class,'muteCircle'])->whereUuid('circle')->middleware('throttle:orbit-route-15');
        Route::get('/me/moments/push-bootstrap', [MomentPushDeviceController::class,'bootstrap'])->middleware('throttle:orbit-route-10');
        Route::post('/me/moments/push-token', [MomentPushDeviceController::class,'register'])->middleware('throttle:orbit-route-8');
        Route::delete('/me/moments/push-token', [MomentPushDeviceController::class,'unregister'])->middleware('throttle:orbit-route-8');
        Route::post('/me/moments/notifications/{notice}/read', [MomentNotificationController::class,'markRead'])->whereUuid('notice')->middleware('throttle:orbit-route-30');
        Route::get('/circles/{circle}/moments', [MomentController::class,'circleFeed'])->whereUuid('circle')->middleware('throttle:orbit-route-45');
        Route::get('/users/{user}/moments', [MomentController::class,'profileFeed'])->whereUuid('user')->middleware('throttle:orbit-route-45');
        Route::get('/moments/receipt/{client}', [MomentController::class,'receipt'])
            ->whereUuid('client')->middleware('throttle:orbit-route-20');
        Route::get('/moments/{moment}', [MomentController::class,'detail'])->whereUuid('moment');
        Route::get('/moments/{moment}/cache-lease', [MomentController::class,'cacheLease'])->whereUuid('moment')->middleware('throttle:orbit-route-40');
        Route::get('/moments/{moment}/media-manifest', [MomentController::class,'manifest'])->whereUuid('moment');
        Route::patch('/moments/{moment}', [MomentController::class,'edit'])->whereUuid('moment')->middleware('throttle:orbit-route-15');
        Route::delete('/moments/{moment}', [MomentLifecycleController::class,'delete'])->whereUuid('moment')->middleware('throttle:orbit-route-12');
        Route::post('/moments/{moment}/audience', [MomentLifecycleController::class,'audience'])->whereUuid('moment')->middleware('throttle:orbit-route-12');
        Route::get('/moments/{moment}/viewers', [MomentInteractionController::class,'viewers'])->whereUuid('moment');
        Route::post('/moments/{moment}/views', [MomentInteractionController::class,'view'])->whereUuid('moment')->middleware('throttle:orbit-route-90');
        Route::put('/moments/{moment}/reaction', [MomentInteractionController::class,'react'])->whereUuid('moment')->middleware('throttle:orbit-route-40');
        Route::delete('/moments/{moment}/reaction', [MomentInteractionController::class,'unreact'])->whereUuid('moment')->middleware('throttle:orbit-route-40');
        Route::get('/moments/{moment}/comments', [MomentInteractionController::class,'comments'])->whereUuid('moment');
        Route::post('/moments/{moment}/comments', [MomentInteractionController::class,'comment'])->whereUuid('moment')->middleware('throttle:orbit-route-30');
        Route::delete('/moments/{moment}/comments/{comment}', [MomentInteractionController::class,'deleteComment'])->whereUuid('moment')->whereUuid('comment')->middleware('throttle:orbit-route-20');
        Route::post('/moments/{moment}/reports', [MomentInteractionController::class,'report'])->whereUuid('moment')->middleware('throttle:orbit-route-8');
        Route::post('/moments/{moment}/comments/{comment}/reports', [MomentInteractionController::class,'report'])
            ->whereUuid('moment')->whereUuid('comment')->middleware('throttle:orbit-route-8');
        // M4 social graph: trusted-device auth, per-IP throttles, per-account quotas,
        // server-side block checks and no-store responses.
        Route::get('/people/suggestions', [SocialGraphController::class, 'suggestions'])->middleware('throttle:orbit-route-20');
        Route::get('/people/search', [SocialGraphController::class, 'search'])->middleware('throttle:orbit-route-30');
        Route::get('/me/social/revision', [SocialGraphController::class, 'revision'])->middleware('throttle:orbit-route-30');
        Route::get('/me/social/discovery', [SocialGraphController::class, 'discovery']);
        Route::patch('/me/social/discovery', [SocialGraphController::class, 'updateDiscovery'])->middleware('throttle:orbit-route-15');
        Route::post('/people/contacts/match', [SocialContactController::class, 'match'])->middleware('throttle:orbit-route-4');
        Route::get('/friends/invites', [SocialInviteController::class, 'listing']);
        Route::post('/friends/invites', [SocialInviteController::class, 'create'])->middleware('throttle:orbit-route-5');
        Route::post('/friends/invites/preview', [SocialInviteController::class, 'preview'])->middleware('throttle:orbit-route-20');
        Route::post('/friends/invites/redeem', [SocialInviteController::class, 'redeem'])->middleware('throttle:orbit-route-10');
        Route::delete('/friends/invites/{id}', [SocialInviteController::class, 'revoke'])->whereUuid('id')->middleware('throttle:orbit-route-20');
        Route::get('/people/{user}/preview', [SocialGraphController::class, 'preview'])->whereUuid('user')->middleware('throttle:orbit-route-60');
        Route::get('/me/favorites',[\App\Modules\Social\Http\Controllers\SocialFavoritesController::class,'index'])->middleware('throttle:orbit-route-30');
        Route::put('/me/favorites/{kind}/{target}',[\App\Modules\Social\Http\Controllers\SocialFavoritesController::class,'update'])->whereUuid('target')->middleware('throttle:orbit-route-30');
        Route::get('/friends', [SocialGraphController::class, 'friends']);
        Route::get('/friends/requests', [SocialGraphController::class, 'requests']);
        Route::post('/friends/requests', [SocialGraphController::class, 'sendRequest'])->middleware('throttle:orbit-route-20');
        Route::post('/friends/requests/{id}/accept', [SocialGraphController::class, 'accept'])->whereUuid('id')->middleware('throttle:orbit-route-30');
        Route::post('/friends/requests/{id}/decline', [SocialGraphController::class, 'decline'])->whereUuid('id')->middleware('throttle:orbit-route-30');
        Route::post('/friends/requests/{id}/cancel', [SocialGraphController::class, 'cancel'])->whereUuid('id')->middleware('throttle:orbit-route-20');
        Route::delete('/friends/{user}', [SocialGraphController::class, 'removeFriend'])->whereUuid('user')->middleware('throttle:orbit-route-30');
        Route::get('/me/blocks', [SocialGraphController::class, 'blocks']);
        Route::post('/me/blocks', [SocialGraphController::class, 'block'])->middleware('throttle:orbit-route-30');
        Route::delete('/me/blocks/{user}', [SocialGraphController::class, 'unblock'])->whereUuid('user')->middleware('throttle:orbit-route-30');
        Route::post('/auth/logout', [IdentityController::class, 'logout']);
        Route::post('/auth/logout-all', [IdentityController::class, 'logoutAll']);
        Route::post('/me/deletion-request', [IdentityController::class, 'requestDeletion']);
        Route::get('/me/deletion-status', [IdentityController::class, 'deletionStatus']);
        Route::post('/me/deletion-cancel', [IdentityController::class, 'cancelDeletion'])->middleware('throttle:orbit-route-30');
        Route::get('/me', [IdentityController::class, 'me']);
        Route::get('/profile-photos/{photo}', [ProfileSettingsController::class, 'photo'])->whereUuid('photo')->middleware('throttle:orbit-route-60');
        Route::get('/me/profile', [ProfileSettingsController::class, 'show']);
        Route::patch('/me/profile', [ProfileSettingsController::class, 'update']);
        Route::get('/me/preferences/notifications', [ProfileSettingsController::class, 'notifications']);
        Route::patch('/me/preferences/notifications', [ProfileSettingsController::class, 'updateNotifications']);
        Route::get('/me/preferences/general', [ProfileSettingsController::class, 'general']);
        Route::patch('/me/preferences/general', [ProfileSettingsController::class, 'updateGeneral']);
        Route::get('/me/preferences/privacy', [ProfileSettingsController::class, 'privacy']);
        Route::patch('/me/preferences/privacy', [ProfileSettingsController::class, 'updatePrivacy']);
        Route::patch('/me/profile-basics', [IdentityController::class, 'updateProfileBasics']);
        Route::post('/me/password', [IdentityController::class, 'enrollPassword']);
        Route::post('/me/identities/google', [\App\Modules\Identity\Http\Controllers\GoogleIdentityController::class,'link'])->middleware('throttle:6,1');
        Route::post('/me/identities/link', [IdentityController::class, 'linkIdentity']);
        Route::get('/me/devices', [IdentityController::class, 'listDevices']);
        Route::get('/me/sessions', [IdentityController::class, 'listSessions']);
        Route::delete('/me/sessions/{session}', [IdentityController::class, 'revokeSession']);
        Route::post('/devices/register', [IdentityController::class, 'registerDevice']);
        Route::post('/devices/recovery/request', [IdentityController::class, 'requestDeviceRecovery']);
        Route::post('/devices/recovery/complete', [IdentityController::class, 'completeDeviceRecovery']);
        Route::get('/devices/registration-status', [IdentityController::class, 'deviceRegistrationStatus']);
        Route::patch('/me/devices/{device}', [IdentityController::class, 'renameDevice']);
        Route::post('/me/devices/{device}/approve', [IdentityController::class, 'approveDevice']);
        Route::delete('/me/devices/{device}', [IdentityController::class, 'revokeDevice']);
    });
});
