<?php

namespace App\Modules\Advertising\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

final class AdvertisingDelivery
{
    public function __construct(private readonly AdvertisingPolicy $policy) {}

    private function proof(string $decision, string $digest, string $expires): string
    {
        return hash_hmac('sha256',$decision.'|'.$digest.'|'.$expires,(string)config('app.key'));
    }

    private function token(object $d): string
    {
        $end=(string)$d->expires_at;
        return rtrim(strtr(base64_encode($d->id.'|'.$end),'+/','-_'),'=').'.'
            .$this->proof($d->id,$d->viewer_digest,$end);
    }

    private function verifyToken(object $d, string $token): bool
    {
        // Constant-time compare of scoped proof; malformed tokens never parse.
        return hash_equals($this->token($d),$token);
    }

    private function present(object $d): ?array
    {
        $campaign=DB::table('ad_campaigns')->where('id',$d->campaign_id)->first();
        if (!$campaign || !( $eligible = $this->policy->eligible($campaign))) return null;
        [$sponsor, $creative]=$eligible;
        if ((int)$d->creative_revision !== (int)$creative->revision
            || now()->gte($d->expires_at) || $d->status !== 'issued') return null;
        $url=URL::temporarySignedRoute('orbit.api.ads.asset',
            now()->addMinutes((int)config('orbit_advertising.asset_minutes',3)),
            ['creative'=>$creative->id,'decision'=>$d->id]);
        return [
            'decision_id'=>$d->id,
            'placement'=>$d->placement_key,
            'creative'=>[
                'title'=>$creative->title,'subtitle'=>$creative->subtitle,
                'image_url'=>$url,'disclosure'=>'Sponsored',
            ],
            'cta'=>['destination_url'=>$creative->cta_url],
            'sponsor'=>[
                'name'=>$sponsor->display_name,
                'venue_address'=>$sponsor->venue_address??null,
                'venue_hours'=>$sponsor->venue_hours??null,
            ],
            'reason'=>'Sponsored placement in Orbit. No private location, friend profile or travel history was used.',
            'expires_at'=>$d->expires_at,
            'measurement_token'=>$this->token($d),
        ];
    }

    public function decision(string $viewer, string $placement, string $requestId,
        ?string $onlyCampaign=null): ?array
    {
        $this->policy->assertAvailable();
        if (!$this->policy->viewerAllowed($viewer)) return null;
        $slot=$this->policy->placement($placement);
        if (!$slot) return null;
        $digest=$this->policy->digest($viewer);
        return DB::transaction(function () use ($digest,$placement,$slot,$requestId,$onlyCampaign): ?array {
            $previous=DB::table('ad_decisions')->where('viewer_digest',$digest)
                ->where('placement_key',$placement)->where('request_id',$requestId)->first();
            if ($previous) {
                // Never issue a second campaign for a previously committed request.
                return $this->present($previous);
            }
            $candidates=DB::table('ad_campaigns as c')
                ->join('ad_campaign_placements as cp','cp.campaign_id','=','c.id')
                ->where('cp.placement_key',$placement)
                ->when($onlyCampaign,fn($q)=>$q->where('c.id',$onlyCampaign))
                ->whereIn('c.status',['active','scheduled'])
                ->where('c.starts_at','<=',now())->where('c.ends_at','>',now())
                ->select('c.*')->orderByDesc('c.priority')->orderBy('c.created_at')
                ->limit(40)->get();
            foreach ($candidates as $campaign) {
                if (!$this->policy->eligible($campaign)) continue;
                // Respect explicit hide/report decisions across retries and sessions.
                if (\Illuminate\Support\Facades\Schema::hasTable('ad_viewer_suppressions')
                    && DB::table('ad_viewer_suppressions')->where('viewer_digest',$digest)
                        ->where('campaign_id',$campaign->id)
                        ->where('until_at','>',now('UTC'))->exists()) continue;
                $day=now('UTC')->format('Y-m-d');
                DB::table('ad_frequency_windows')->insertOrIgnore([
                    'id'=>(string)Str::uuid7(),
                    'viewer_digest'=>$digest,'campaign_id'=>$campaign->id,
                    'placement_key'=>$placement,'window_start_utc'=>$day,
                    'decisions'=>0,'impressions'=>0,
                ]);
                $window=DB::table('ad_frequency_windows')
                    ->where('viewer_digest',$digest)->where('campaign_id',$campaign->id)
                    ->where('placement_key',$placement)->where('window_start_utc',$day)
                    ->lockForUpdate()->first();
                if (!$window
                    || $window->decisions >= $slot->daily_decision_cap
                    || $window->impressions >= $slot->daily_impression_cap) continue;
                $id=(string)Str::uuid7();
                $inserted=DB::table('ad_decisions')->insertOrIgnore([
                    'id'=>$id,'campaign_id'=>$campaign->id,'placement_key'=>$placement,
                    'viewer_digest'=>$digest,'request_id'=>$requestId,
                    'creative_revision'=>$campaign->creative_revision,
                    'issued_at'=>now('UTC'),
                    'expires_at'=>now('UTC')->addMinutes((int)config('orbit_advertising.decision_minutes',10)),
                    'status'=>'issued',
                ]);
                if ($inserted !== 1) {
                    // Another concurrent request committed this idempotency key.
                    // Never charge a second window debit or choose a new ad.
                    $same=DB::table('ad_decisions')->where('viewer_digest',$digest)
                        ->where('placement_key',$placement)
                        ->where('request_id',$requestId)->lockForUpdate()->first();
                    return $same ? $this->present($same) : null;
                }
                DB::table('ad_frequency_windows')->where('id',$window->id)->update([
                    'decisions'=>$window->decisions+1,'last_decision_at'=>now('UTC'),
                ]);
                return $this->present(DB::table('ad_decisions')->where('id',$id)->first());
            }
            return null;
        },3);
    }

    /**
     * Sponsor-only map pins. Selection is based solely on the currently visible
     * map viewport. No user's location, journey or social graph is provided
     * to any advertiser, and Google cannot serve map pins.
     */
    public function mapPins(string $viewer,array $bounds): array
    {
        if (!$this->policy->viewerAllowed($viewer) || !$this->policy->placement('map.pin')
            || (!\Illuminate\Support\Facades\Schema::hasColumn('ad_sponsors','venue_latitude')
             || !\Illuminate\Support\Facades\Schema::hasColumn('ad_sponsors','venue_longitude'))) return [];
        if ($bounds['north']-$bounds['south']>5 || $bounds['east']-$bounds['west']>5) return [];
        $ids=DB::table('ad_campaigns as c')
            ->join('ad_campaign_placements as cp','cp.campaign_id','=','c.id')
            ->join('ad_sponsors as sponsor','sponsor.id','=','c.sponsor_id')
            ->where('cp.placement_key','map.pin')
            ->whereBetween('sponsor.venue_latitude',[$bounds['south'],$bounds['north']])
            ->whereBetween('sponsor.venue_longitude',[$bounds['west'],$bounds['east']])
            ->whereNotNull('sponsor.venue_address')
            ->whereIn('c.status',['active','scheduled'])
            ->where('c.starts_at','<=',now('UTC'))->where('c.ends_at','>',now('UTC'))
            ->orderByDesc('c.priority')->orderBy('c.created_at')->limit(30)
            ->pluck('c.id');
        $pins=[];
        foreach ($ids as $id) {
            $campaign=DB::table('ad_campaigns')->where('id',$id)->first();
            if (!$campaign || !$this->policy->eligible($campaign)) continue;
            $entry=$this->decision($viewer,'map.pin',(string)Str::uuid7(),$id);
            if (!$entry) continue;
            $sponsor=DB::table('ad_sponsors')->where('id',$campaign->sponsor_id)->first();
            if (!$sponsor || $sponsor->venue_latitude===null ||
                $sponsor->venue_longitude===null) continue;
            $entry['map']=[
                'latitude'=>(float)$sponsor->venue_latitude,
                'longitude'=>(float)$sponsor->venue_longitude,
                'address'=>$sponsor->venue_address,
                'hours'=>$sponsor->venue_hours,
            ];
            $pins[]=$entry;
            if (count($pins)>=min(3,(int)config('orbit_advertising.cadence.map_max_pins',3))) break;
        }
        return $pins;
    }

    public function record(string $viewer, string $id, string $event, string $eventId,
        string $token, ?int $visibleMs): array
    {
        $this->policy->assertAvailable();
        abort_unless($this->policy->viewerAllowed($viewer),404,'Decision unavailable.');
        return DB::transaction(function () use ($viewer,$id,$event,$eventId,$token,$visibleMs): array {
            $d=DB::table('ad_decisions')->where('id',$id)->lockForUpdate()->first();
            abort_unless($d && hash_equals($d->viewer_digest,$this->policy->digest($viewer))
                && $this->verifyToken($d,$token), 404,'Decision unavailable.');
            $campaign=DB::table('ad_campaigns')->where('id',$d->campaign_id)->first();
            abort_unless($campaign && $this->policy->placement($d->placement_key)
                && $this->policy->eligible($campaign)
                && $d->status==='issued' && now()->lt($d->expires_at)
                && (int)$d->creative_revision===(int)$campaign->creative_revision,
                404,'Decision unavailable.');
            $existing=DB::table('ad_measurement_events')
                ->where('decision_id',$id)->where('event_type',$event)->first();
            if ($existing) return ['accepted'=>true,'deduplicated'=>true];
            if ($event==='impression') {
                // A network decision is never automatically counted as a view.
                // The threshold is policy-gated until product approval.
                abort_unless($visibleMs!==null && $visibleMs >= (int)config('orbit_advertising.minimum_visible_ms'),422,
                    'Viewability evidence insufficient.');
            } elseif ($event==='click') {
                abort_unless($d->impression_at!==null,422,'Click requires a verified impression.');
            }
            $slot=$this->policy->placement($d->placement_key);
            $day=\Illuminate\Support\Carbon::parse($d->issued_at)->utc()->toDateString();
            $window=DB::table('ad_frequency_windows')
                ->where('viewer_digest',$d->viewer_digest)
                ->where('campaign_id',$d->campaign_id)
                ->where('placement_key',$d->placement_key)
                ->where('window_start_utc',$day)->lockForUpdate()->first();
            abort_unless($window,409,'Frequency window unavailable.');
            if ($event==='impression') {
                abort_unless($window->impressions<$slot->daily_impression_cap,429,'Impression limit reached.');
            }
            DB::table('ad_measurement_events')->insert([
                'id'=>(string)Str::uuid7(),'decision_id'=>$id,
                'event_type'=>$event,'client_event_id'=>$eventId,
                'accepted_at'=>now('UTC'),'proof_digest'=>hash('sha256',$token),
            ]);
            if ($event==='impression' || $event==='click') {
                DB::table('ad_decisions')->where('id',$id)->update([
                    $event==='impression'?'impression_at':'click_at'=>now('UTC'),
                ]);
            }
            if (in_array($event,['hide','report'],true)
                && \Illuminate\Support\Facades\Schema::hasTable('ad_viewer_suppressions')) {
                DB::table('ad_viewer_suppressions')->updateOrInsert([
                    'viewer_digest'=>$d->viewer_digest,'campaign_id'=>$d->campaign_id,
                ],[
                    'action'=>$event,'until_at'=>now('UTC')->addDays(30),
                    'created_at'=>now('UTC'),
                ]);
            }
            if ($event==='impression') DB::table('ad_frequency_windows')->where('id',$window->id)
                ->update(['impressions'=>$window->impressions+1]);
            if ($event==='impression' || $event==='click') {
                DB::table('ad_daily_aggregates')->insertOrIgnore([
                    'campaign_id'=>$d->campaign_id,'placement_key'=>$d->placement_key,
                    'day_utc'=>now('UTC')->toDateString(),
                    'impressions'=>0,'clicks'=>0,'updated_at'=>now('UTC'),
                ]);
                DB::table('ad_daily_aggregates')->where('campaign_id',$d->campaign_id)
                    ->where('placement_key',$d->placement_key)
                    ->where('day_utc',now('UTC')->toDateString())
                    ->increment($event==='impression'?'impressions':'clicks',1,['updated_at'=>now('UTC')]);
            }
            return ['accepted'=>true,'deduplicated'=>false];
        },3);
    }

    public function authorizeAsset(string $viewer, string $creative, string $decision): object
    {
        $this->policy->assertAvailable();
        abort_unless($this->policy->viewerAllowed($viewer),404,'Asset unavailable.');
        $d=DB::table('ad_decisions')->where('id',$decision)->first();
        abort_unless($d && hash_equals($d->viewer_digest,$this->policy->digest($viewer))
            && now()->lt($d->expires_at) && $this->policy->placement($d->placement_key),
            404,'Asset unavailable.');
        $campaign=DB::table('ad_campaigns')->where('id',$d->campaign_id)->first();
        $eligible=$campaign ? $this->policy->eligible($campaign) : null;
        abort_unless($eligible && $eligible[1]->id===$creative
            && (int)$eligible[1]->revision===(int)$d->creative_revision,
            404,'Asset unavailable.');
        return $eligible[1];
    }
}
