<?php

namespace App\Modules\Advertising\Services;

use App\Modules\CheckIn\Services\CheckInAccessPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AdvertisingPolicy
{
    public function __construct(private readonly CheckInAccessPolicy $sessions) {}

    public function installed(): bool
    {
        foreach (['ad_sponsors','ad_sponsor_contacts','ad_creatives','ad_creative_revisions',
            'ad_campaigns','ad_placements','ad_campaign_placements','ad_decisions',
            'ad_frequency_windows','ad_measurement_events','ad_daily_aggregates','ad_admin_audits'] as $table) {
            if (!Schema::hasTable($table)) return false;
        }
        return true;
    }

    public function trusted(string $user, string $device): void
    {
        $this->sessions->assertSession($user, $device);
    }

    // Shared state machine for the Admin controls and the locked transition.
    // Only an active wildcard-permission Super Admin may skip submission.
    public static function campaignNextStates(string $state, bool $canSelfApprove): array
    {
        return match ($state) {
            'draft'=>$canSelfApprove ? ['approved','pending','archived'] : ['pending','archived'],
            'pending'=>['draft','approved','rejected','archived'],
            'approved'=>['scheduled','active','archived'],
            'scheduled'=>['active','paused','completed','archived'],
            'active'=>['paused','completed'],
            'paused'=>['scheduled','active','completed','archived'],
            'rejected'=>['draft','archived'],
            'completed'=>['archived'],
            default=>[],
        };
    }

    // Campaign status is calendar state, not a promise of ad delivery.
    public static function calendarState(object $campaign, \Carbon\CarbonInterface $at): string
    {
        if ($at->gte(\Illuminate\Support\Carbon::parse($campaign->ends_at,'UTC'))) return 'completed';
        return $at->lt(\Illuminate\Support\Carbon::parse($campaign->starts_at,'UTC'))
            ? 'scheduled' : 'active';
    }

    public function policyApproved(): bool
    {
        return config('orbit_advertising.retention_approved') === true
            && config('orbit_advertising.privacy_approved') === true
            && config('orbit_advertising.age_protection_approved') === true
            && config('orbit_advertising.viewability_approved') === true
            && is_int(config('orbit_advertising.minimum_visible_ms'))
            && config('orbit_advertising.minimum_visible_ms') > 0;
    }

    public function available(): bool
    {
        return $this->installed() && config('orbit_advertising.enabled') === true
            && $this->policyApproved();
    }

    /**
     * Every advertisement decision rechecks subscription and emergency state.
     * All members of an SOS Circle, its trusted responders and its initiator
     * must remain free of advertising until the incident closes.
     */
    public function viewerAllowed(string $user): bool
    {
        if (!$this->available()) return false;
        if (!Schema::hasTable('sos_incidents') || !Schema::hasTable('sos_recipients')
            || !Schema::hasTable('circle_members')) return false;
        $active=DB::table('sos_incidents as incident')
            ->where('incident.status','active')
            ->where(function ($q) use ($user): void {
                $q->where('incident.initiator_id',$user)
                    ->orWhereExists(function ($recipient) use ($user): void {
                        $recipient->selectRaw('1')->from('sos_recipients as responder')
                            ->whereColumn('responder.incident_id','incident.id')
                            ->where('responder.user_id',$user);
                    })
                    ->orWhereExists(function ($member) use ($user): void {
                        $member->selectRaw('1')->from('circle_members as member')
                            ->whereColumn('member.circle_id','incident.circle_id')
                            ->where('member.user_id',$user)
                            ->whereNull('member.removed_at');
                    });
            })->exists();
        if ($active) return false;
        // Legacy sandbox plus/lite never imply Gold or Family entitlements.
        if (Schema::hasTable('billing_entitlements')) {
            $adFree=DB::table('billing_entitlements')->where('user_id',$user)
                ->whereIn('tier',['gold','family'])
                ->whereIn('state',['active','grace'])
                ->where('effective_until','>',now('UTC'))->exists();
            if ($adFree) return false;
        }
        return true;
    }

    public function assertAvailable(): void
    {
        abort_unless($this->available(), 503, 'Advertisements unavailable.');
    }

    public function placement(string $key): ?object
    {
        if (!$this->available() || !in_array($key, config('orbit_advertising.slots', []), true)) {
            return null;
        }
        $slot=DB::table('ad_placements')->where('key',$key)->first();
        if (!$slot || !$slot->enabled || $slot->daily_decision_cap === null
            || $slot->daily_impression_cap === null
            || (int)$slot->daily_decision_cap < 1 || (int)$slot->daily_impression_cap < 1) {
            return null;
        }
        return $slot;
    }

    public function digest(string $user): string
    {
        // No raw person identifier stored in advertising records.
        return hash_hmac('sha256', $user, (string) config('app.key'));
    }

    public function destinationIsSafe(string $url, string $domain): bool
    {
        $parts=parse_url($url);
        if (!is_array($parts)
            || strtolower((string)($parts['scheme']??'')) !== 'https'
            || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['port']) || isset($parts['fragment'])) return false;
        $host=strtolower(rtrim((string)$parts['host'],'.'));
        return $host === strtolower(rtrim($domain,'.'))
            && filter_var($host, FILTER_VALIDATE_IP) === false
            && $host !== 'localhost'
            && preg_match('/^[a-z0-9][a-z0-9.-]*\.[a-z]{2,}$/D', $host) === 1;
    }

    public function eligible(object $campaign): ?array
    {
        if (!in_array($campaign->status,['active','scheduled'],true)
            || now()->lt($campaign->starts_at) || now()->gte($campaign->ends_at)) return null;
        return $this->approvedAssets($campaign);
    }

    // Shared sponsor, creative revision and destination gate for approval and delivery.
    public function approvedAssets(object $campaign): ?array
    {
        $sponsor=DB::table('ad_sponsors')->where('id',$campaign->sponsor_id)->first();
        $creative=DB::table('ad_creatives')->where('id',$campaign->creative_id)->first();
        if (!$sponsor || !$creative
            || $sponsor->status !== 'verified' || $sponsor->verification_status !== 'verified'
            || $sponsor->archived_at !== null
            || $creative->status !== 'approved'
            || $creative->sponsor_id !== $sponsor->id
            || (int)$creative->revision !== (int)$campaign->creative_revision
            || !$this->destinationIsSafe($creative->cta_url,$sponsor->approved_domain)) return null;
        return [$sponsor, $creative];
    }
}
