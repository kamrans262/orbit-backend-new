<?php

namespace App\Modules\Notifications\Services;

use App\Modules\CheckIn\Services\CheckInAccessPolicy;
use App\Modules\Messaging\Services\MessagingAccessPolicy;
use App\Modules\Moments\Services\MomentPolicy;
use App\Modules\Ping\Services\PingAccessPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class NotificationPolicy
{
    public function installed(): bool
    {
        foreach (['notification_events','notification_inbox','notification_device_tokens',
            'notification_jobs','notification_controls','notification_attempts',
            'notification_templates','notification_admin_audits'] as $table) {
            if (!Schema::hasTable($table)) return false;
        }
        return true;
    }

    public function assertReady(): void
    {
        abort_unless(config('orbit_notifications.enabled') === true, 503, 'Notifications unavailable.');
        abort_unless($this->installed(), 503, 'Notification schema not provisioned.');
    }

    public function actor(Request $request): array
    {
        $this->assertReady();
        $session = $request->attributes->get('orbit_session');
        abort_unless($session, 401);
        $user = (string) $session->user_id;
        $device = (string) $session->device_id;
        $active = DB::table('orbit_users')->where('id', $user)
            ->where('status', 'active')->whereNull('deletion_requested_at')->exists();
        $trusted = DB::table('devices')->where('id', $device)->where('user_id', $user)
            ->where('trust_state', 'trusted')->whereNotNull('approved_at')
            ->whereNull('revoked_at')->exists();
        abort_unless($active && $trusted, 403, 'Trusted active session required.');
        return [$user, $device];
    }

    public function enabled(string $key, bool $default = true): bool
    {
        if (!$this->installed()) return false;
        $value = DB::table('notification_controls')->where('key', $key)->value('enabled');
        return $value === null ? ($key === 'channel.push' ? false : $default) : (bool) $value;
    }

    public function preference(string $user, string $key, bool $default = false): bool
    {
        $raw = DB::table('orbit_user_preferences')->where('user_id', $user)->value('notifications');
        $pref = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($pref) ? (($pref[$key] ?? $default) === true) : $default;
    }

    /**
     * Supplemental opt-out for categories absent from M3's seven-key legacy
     * settings. Account security cannot be disabled through this endpoint.
     * Default true maintains compatibility for existing accounts.
     */
    public function optionalCategoryPreference(string $user, string $category): bool
    {
        if (!in_array($category, ['messages', 'friends'], true)) return true;
        if (!Schema::hasTable('notification_category_preferences')) return true;
        $state = DB::table('notification_category_preferences')
            ->where('user_id', $user)->where('category', $category)->value('enabled');
        return $state === null ? true : (bool) $state;
    }

    public function categoryEnabled(string $user, string $category, bool $push = false): bool
    {
        if (!$this->enabled('channel.'.($push?'push':'in_app')))return false;
        if (!in_array($category, config('orbit_notifications.categories', []), true)
            || !$this->enabled('category.'.$category)) return false;
        if ($push && !$this->preference($user, 'push_notifications_enabled')) return false;
        return match ($category) {
            'moments' => $this->preference($user, 'moments_notifications_enabled'),
            'pings' => $this->preference($user, 'ping_notifications_enabled'),
            'circles', 'check_ins' => $this->preference($user, 'circle_updates_enabled'),
            // Existing seven-key M3 preferences have no separate message or
            // friend switches; a new preference must be designed in Stage 3.
            'messages', 'friends' => $this->optionalCategoryPreference($user, $category),
            'plans' => true,
            'sos' => !$push, // Dedicated Safety transport owns emergency push.
            'security' => true,
            default => false,
        };
    }

    public function targetAllowed(string $category, string $target, string $user,
                                  ?string $context = null, ?string $type = null,
                                  bool $historicalInbox = false): bool
    {
        // Projection and delivery are not exempt from account suspension or
        // a pending deletion request, even if an old device session survives.
        if (!DB::table('orbit_users')->where('id', $user)->where('status', 'active')
            ->whereNull('deletion_requested_at')->exists()) return false;
        if (!$this->categoryEnabled($user, $category)) return false;
        if ($context && str_starts_with($context, 'circle:')
            && $category!=='messages') {
            $circle = substr($context, 7);
            if (DB::table('notification_context_mutes')
                ->where('user_id', $user)->where('context_type', 'circle')
                ->where('context_id', $circle)->where('category', $category)->exists()) return false;
        }
        if ($category === 'moments' && $context && str_starts_with($context,'circle:')
            && \Illuminate\Support\Facades\Schema::hasTable('moment_notification_muted_circles')
            && DB::table('moment_notification_muted_circles')
                ->where('user_id',$user)->where('circle_id',substr($context,7))->exists())
            return false;
        if ($category === 'sos') {
            $safety=app(\App\Modules\Safety\Services\SosPolicy::class);
            if(config('orbit_sos.enabled')!==true || !$safety->installed())return false;
            if(in_array($type,['sos.contact_requested','sos.contact_accepted'],true)){
                $contact=DB::table('sos_trusted_contacts')->where('id',$target)->first();
                if(!$contact || !$safety->active($contact->owner_id) || !$safety->active($contact->recipient_id))return false;
                $social=app(\App\Modules\Social\Services\SocialGraphService::class);
                if(!$social->isFriend($contact->owner_id,$contact->recipient_id) || $social->isBlockedEitherWay($contact->owner_id,$contact->recipient_id))return false;
                return $type==='sos.contact_requested' ? $contact->state==='requested' && $contact->recipient_id===$user
                    : $contact->state==='accepted' && $contact->owner_id===$user;
            }
            if($type!=='sos.received')return false;
            $incident=DB::table('sos_incidents')->where('id',$target)->first();
            return $incident && $incident->initiator_id!==$user && $safety->canView($incident,$user);
        }
        if ($category === 'moments') {
            $notice = DB::table('moments')->where('id', $target)->first();
            return $notice !== null
                && app(MomentPolicy::class)->context($notice, $user, $context) !== null;
        }
        if ($category === 'pings') {
            $row = DB::table('pings')->where('id', $target)
                ->where('recipient_id', $user)->first();
            return $row !== null && app(PingAccessPolicy::class)->allows(
                (string) $row->sender_id, $user, (string) $row->context_type,
                $row->context_id ? (string) $row->context_id : null);
        }
        if ($category === 'check_ins') {
            $row = DB::table('checkins')->where('id', $target)->first();
            return $row !== null && $row->creator_id !== $user
                && app(CheckInAccessPolicy::class)->canRead($row, $user);
        }
        if ($category === 'messages') {
            $row = DB::table('messaging_messages')->where('id', $target)
                ->whereNull('redacted_at')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at','>',now()))
                ->first();
            if (!$row || $row->sender_id === $user) return false;
            $conversation = DB::table('messaging_conversations')
                ->where('id', $row->conversation_id)->first();
            if (!$conversation) return false;
            $hasEnvelope = DB::table('messaging_envelopes as e')
                ->join('devices as d', 'd.id', '=', 'e.recipient_device_id')
                ->where('e.message_id', $target)->where('d.user_id', $user)
                // Only an already-issued account inbox notice may retain historical
                // device delivery proof. Never grant media or message access.
                ->when(!$historicalInbox,fn($q)=>$q->whereNull('d.revoked_at'))->exists();
            if (!$hasEnvelope) return false;
            $access = app(MessagingAccessPolicy::class);
            if ($conversation->kind === 'direct') {
                return $access->canDirect($user, (string) $row->sender_id)
                    && DB::table('messaging_members')->where('conversation_id', $row->conversation_id)
                    ->where('user_id', $user)->whereNull('left_at')->exists();
            }
            return $conversation->kind === 'circle' && $conversation->circle_id
                && $access->canCirclePair((string) $conversation->circle_id,
                    (string) $row->sender_id, $user);
        }
        if ($category === 'plans') {
            $plan=DB::table('plans')->where('id',$target)->first();
            if(!$plan || !app(\App\Modules\Plans\Services\PlanPolicy::class)
                ->canViewRecord($plan,$user))return false;
            if($type==='plan.invited')
                return DB::table('plan_invitees')->where('plan_id',$target)
                    ->where('user_id',$user)->where('state','invited')->exists();
            if($type==='plan.reminder')
                return $plan->status==='scheduled'
                    && ($plan->organizer_id===$user
                        || DB::table('plan_invitees')->where('plan_id',$target)
                            ->where('user_id',$user)->where('state','joined')->exists());
            return in_array($type,['plan.updated','plan.cancelled','plan.rsvp'],true);
        }
        if ($category === 'security') {
            $event=DB::table('orbit_identity_events')->where('id',$target)
                ->where('user_id',$user)->first();
            return $event!==null && in_array($event->action,[
                'auth.password_reset','auth.logout_all','device.approved',
                'device.recovery_completed','session.revoked',
                'location.sharing_started','location.sharing_stopped',
            ],true);
        }
        if ($category === 'friends') {
            $request=DB::table('friend_requests')->where('id',$target)->first();
            if(!$request)return false;
            $social=app(\App\Modules\Social\Services\SocialGraphService::class);
            if($social->isBlockedEitherWay((string)$request->sender_id,
                (string)$request->recipient_id))return false;
            if($type==='friend.requested')return $request->status==='pending'
                && $request->recipient_id===$user;
            if($type==='friend.accepted')return $request->status==='accepted'
                && $request->sender_id===$user
                && $social->isFriend((string)$request->sender_id,(string)$request->recipient_id);
            return false;
        }
        if ($category === 'circles') {
            if(in_array($type,['circle.role_changed','circle.permission_revoked'],true)){
                return DB::table('circles')->where('id',$target)
                    ->whereNull('archived_at')->exists()
                    && app(\App\Modules\Circle\Services\CircleAccessPolicy::class)
                        ->isMember($target,$user);
            }
            if(config('orbit_circle.targeted_invites_enabled')!==true)return false;
            $invite=DB::table('circle_invites')->where('id',$target)->first();
            if(!$invite)return false;
            $circle=DB::table('circles')->where('id',$invite->circle_id)
                ->whereNull('archived_at')->first();
            if(!$circle)return false;
            $social=app(\App\Modules\Social\Services\SocialGraphService::class);
            $access=app(\App\Modules\Circle\Services\CircleAccessPolicy::class);
            if(!$access->isMember($invite->circle_id,$invite->inviter_id)
                || $social->isBlockedEitherWay($invite->inviter_id,$invite->invitee_id))return false;
            if($type==='circle.invited')return $invite->status==='pending'
                && $invite->invitee_id===$user
                && $invite->expires_at && now()->lt($invite->expires_at)
                && $social->isFriend($invite->inviter_id,$invite->invitee_id);
            if($type==='circle.joined')return $invite->status==='accepted'
                && $invite->inviter_id===$user
                && $access->isMember($invite->circle_id,$invite->invitee_id);
            return false;
        }
        // Other categories are available only when an audited producer/policy
        // is added, never inferred from a guessed client supplied object ID.
        return false;
    }

    /** Mutes are private owner settings; never infer access from a UUID. */
    public function canMuteContext(string $user,string $category,
                                   string $contextType,string $contextId):bool
    {
        if(!in_array($category,['moments','pings','check_ins','circles','messages'],true))
            return false;
        if($contextType==='circle'){
            return app(\App\Modules\Circle\Services\CircleAccessPolicy::class)
                ->isMember($contextId,$user)
                && DB::table('circles')->where('id',$contextId)
                    ->whereNull('archived_at')->exists();
        }
        return $contextType==='conversation' && $category==='messages'
            && DB::table('messaging_members')
                ->where('conversation_id',$contextId)->where('user_id',$user)
                ->whereNull('left_at')->exists();
    }

    /** Muting suppresses push, but never removes an authorized inbox record. */
    public function pushAllowed(object $notice, string $user): bool
    {
        if(!$this->categoryEnabled($user,(string)$notice->category,true)
            || !$this->canView($notice,$user))return false;
        if($notice->category!=='messages')return true;
        if(!$this->targetAllowed((string)$notice->category,(string)$notice->target_id,$user,
            $notice->context_id,(string)$notice->type))return false;
        $message=DB::table('messaging_messages')->where('id',$notice->target_id)->first();
        if(!$message)return false;
        $member=DB::table('messaging_members')
            ->where('conversation_id',$message->conversation_id)
            ->where('user_id',$user)->whereNull('left_at')->first();
        if(!$member)return false;
        if($member->muted_until!==null && now()->lt($member->muted_until))return false;
        if(DB::table('notification_context_mutes')
            ->where('user_id',$user)->where('context_type','conversation')
            ->where('context_id',$message->conversation_id)
            ->where('category','messages')->exists())return false;
        $conversation=DB::table('messaging_conversations')
            ->where('id',$message->conversation_id)->first();
        if($conversation && $conversation->kind==='circle'
            && $conversation->circle_id
            && DB::table('notification_context_mutes')
                ->where('user_id',$user)->where('context_type','circle')
                ->where('context_id',$conversation->circle_id)
                ->where('category','messages')->exists())return false;
        return true;
    }

    public function canView(object $notice, string $user): bool
    {
        if ($notice->recipient_user_id !== $user || $notice->invalidated_at
            || ($notice->expires_at && now()->gte($notice->expires_at))) return false;
        $template = DB::table('notification_templates')
            ->where('key', $notice->template_key)->first();
        return $template && $template->enabled
            && $this->targetAllowed((string) $notice->category,
                (string) $notice->target_id, $user, $notice->context_id,
                (string) $notice->type, historicalInbox:true);
    }
}
