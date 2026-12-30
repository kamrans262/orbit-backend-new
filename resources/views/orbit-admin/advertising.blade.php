@extends('orbit-admin.layout')
@section('title','Advertisements & Sponsorships')
@section('crumb') ADVERTISEMENTS / {{ strtoupper($area) }} @endsection
@section('content')
<div class="page-heading">
  <div>
    <p class="eyebrow">SPONSORSHIP / AD OPERATIONS</p>
    <h1>Advertisements &amp; Sponsorships</h1>
    <p>Manage sponsor verification, creative approvals, campaigns, allowed placements and privacy-safe performance. No subscription, billing or member profiling is included.</p>
  </div>
</div>
<section class="panel">
  <div class="panel-head"><div>
    <h2>Advertising workspace</h2>
    <p>Uses only the approved Orbit Admin navigation, forms, cards, tables and confirmation styles. Advertisements remain globally disabled until the policy gates are approved.</p>
  </div></div>
  <div class="heading-actions" style="display:flex;flex-wrap:wrap;gap:8px">
    @foreach(\App\Modules\Config\Services\AdminNavigation::workspace(auth()->guard('admin')->user(), 'advertising') as $link)
      <a class="btn {{ request()->routeIs(...$link['patterns'])?'primary':'secondary' }}" href="{{ route($link['route']) }}">{{ $link['title'] }}</a>
    @endforeach
  </div>
</section>
@if(!$ready)
<section class="panel"><div class="admin-guidance">The advertising database schema has not been provisioned in this environment. Advertising cannot serve or accept changes until its migration is applied in an explicitly approved deployment.</div></section>
@else
@if(in_array($area,['creatives','campaigns'],true) && auth()->guard('admin')->user()?->canPerform('advertising.manage'))
  <datalist id="advertising-sponsor-choices">@foreach($sponsorChoices as $choice)<option value="{{ $choice->id }}">{{ $choice->display_name }}</option>@endforeach</datalist>
  <datalist id="advertising-creative-choices">@foreach($creativeChoices as $choice)<option value="{{ $choice->id }}">{{ $choice->title }}</option>@endforeach</datalist>
@endif
@if($area==='overview')
<div class="stat-grid">
  @foreach(['Sponsor records'=>$counts['sponsors'],'Verified sponsors'=>$counts['verified'],
    'Creative submissions'=>$counts['creatives'],'Awaiting creative review'=>$counts['awaiting_review'],
    'Campaigns'=>$counts['campaigns'],'Active campaign states'=>$counts['active']] as $label=>$value)
    <article class="stat-card"><span class="stat-label">{{ $label }}</span><strong>{{ number_format($value) }}</strong></article>
  @endforeach
</div>
<section class="panel">
  <div class="panel-head"><div><h2>Delivery posture &amp; privacy</h2></div></div>
  <div class="admin-kv">
    <div class="kv"><small>Module delivery configuration</small><strong>{{ config('orbit_advertising.enabled')?'Enabled by environment':'Disabled by default' }}</strong></div>
    <div class="kv"><small>Required rollout approvals</small><strong>{{ app(\App\Modules\Advertising\Services\AdvertisingPolicy::class)->policyApproved()?'All environment approvals present':'Not fully authorized' }}</strong></div>
    <div class="kv"><small>Serving eligible now</small><strong>{{ app(\App\Modules\Advertising\Services\AdvertisingPolicy::class)->available()?'Environment gate available; placement and sponsor ACL still required':'Disabled' }}</strong></div>
    <div class="kv"><small>Authorized UI surfaces</small><strong>Home promo card; Moments promo card (both individually disabled at migration)</strong></div>
    <div class="kv"><small>Member tracking</small><strong>Only signed decision receipts; aggregate counts. No personal profiles or GPS</strong></div>
    <div class="kv"><small>Excluded workflows</small><strong>Messages, SOS, notifications, Activity Feed and Subscription Billing</strong></div>
  </div>
</section>
@elseif($area==='sponsors')
  @if(auth()->guard('admin')->user()?->canPerform('advertising.manage'))
<section class="panel">
  <div class="panel-head"><div><h2>Create sponsor</h2><p>Register the sponsor and its approved destination before verification.</p></div></div>
  <form method="post" action="{{ route('orbit.admin.advertising.sponsors.create') }}">@csrf
    <label>Sponsor display name<input type="text" name="display_name" maxlength="150" required></label>
    <label>Legal name<input type="text" name="legal_name" maxlength="180" required></label>
    <label>Verified destination domain (hostname only)<input type="text" name="approved_domain" maxlength="190" required placeholder="sponsor.example"></label>
    <label>Confidential contact email (optional)<input type="email" name="contact" maxlength="190"></label>
    <p class="record-note">Optional public business venue for sponsored Orbit Map pins. Never enter a customer's home or private location.</p>
    <label>Venue address<input name="venue_address" maxlength="250" placeholder="Public business address"></label>
    <label>Venue latitude<input name="venue_latitude" type="number" step="any" min="-90" max="90"></label>
    <label>Venue longitude<input name="venue_longitude" type="number" step="any" min="-180" max="180"></label>
    <label>Public opening hours<input name="venue_hours" maxlength="180"></label>
    <label>Reason<input type="text" name="reason" minlength="10" maxlength="500" required></label>
    <label><input type="checkbox" name="confirm" value="1" required> Confirm sponsor creation</label>
    <button type="submit" class="btn primary">Create Sponsor Draft</button>
  </form>
</section>
  @endif
<section class="panel">
  <div class="panel-head"><div><h2>Sponsor directory</h2><p>Draft sponsor records require verification by another operator or a Super Admin. A suspended or archived sponsor immediately stops all delivery.</p></div></div>
  @include('orbit-admin.partials.advertising-filters', ['area'=>$area])

  <div class="record-list">
    @forelse($sponsors as $sponsor)
    <article class="record-card">
      <header class="record-header"><div><h3>{{ $sponsor->display_name }}</h3><code class="record-id">{{ $sponsor->id }}</code></div><span class="pill {{ in_array($sponsor->status,['verified','approved','active'],true)?'success':(in_array($sponsor->status,['rejected','suspended'],true)?'danger':($sponsor->status==='pending'?'pending':'neutral')) }}">{{ ucfirst($sponsor->status) }}</span></header>
      <div class="record-body">
        <dl class="record-meta">
          <div><dt>Legal name</dt><dd>{{ $sponsor->legal_name }}</dd></div>
          <div><dt>Verification</dt><dd>{{ ucfirst($sponsor->verification_status) }}</dd></div>
          <div class="wide"><dt>Approved domain</dt><dd>{{ $sponsor->approved_domain }}</dd></div>
          @if($sponsor->venue_address)<div class="wide"><dt>Public venue</dt><dd>{{ $sponsor->venue_address }} @if($sponsor->venue_hours) · {{ $sponsor->venue_hours }} @endif</dd></div>@endif
        </dl>
        <div class="record-actions">
          @if(auth()->guard('admin')->user()?->canPerform('advertising.manage') && $sponsor->status!=='archived')
          <details class="record-action"><summary>Edit Sponsor</summary>
          <form method="post" action="{{ route('orbit.admin.advertising.sponsors.edit',['sponsor'=>$sponsor->id]) }}">@csrf
            <label>Display name<input name="display_name" required maxlength="150" value="{{ $sponsor->display_name }}"></label>
            <label>Legal name<input name="legal_name" required maxlength="180" value="{{ $sponsor->legal_name }}"></label>
            <label>Destination domain<input name="approved_domain" required maxlength="190" value="{{ $sponsor->approved_domain }}"></label>
            <label>Additional encrypted contact email (optional)<input type="email" name="contact" maxlength="190"></label>
            <label>Public venue address<input name="venue_address" maxlength="250" value="{{ $sponsor->venue_address }}"></label>
            <label>Venue latitude<input name="venue_latitude" type="number" step="any" min="-90" max="90" value="{{ $sponsor->venue_latitude }}"></label>
            <label>Venue longitude<input name="venue_longitude" type="number" step="any" min="-180" max="180" value="{{ $sponsor->venue_longitude }}"></label>
            <label>Opening hours<input name="venue_hours" maxlength="180" value="{{ $sponsor->venue_hours }}"></label>
            <p class="record-note">Changing venue details resets independent sponsor verification.</p>
            <label>Reason<input name="reason" minlength="10" maxlength="500" required></label>
            <label><input type="checkbox" name="confirm" value="1" required> Confirm details update</label>
            <button class="btn secondary">Save Sponsor</button>
          </form></details>
          <div class="record-action"><h4>Verification &amp; status</h4>
          <form method="post" action="{{ route('orbit.admin.advertising.sponsors.status',['sponsor'=>$sponsor->id]) }}">@csrf
            <label>Action<select name="status" required>
              @foreach(['verified'=>'Verify independently','suspended'=>'Suspend','archived'=>'Archive'] as $code=>$label)
                @if($sponsor->status!==$code && ($code!=='verified' || $sponsor->created_by!==auth()->guard('admin')->id() || $canSelfApprove))<option value="{{ $code }}">{{ $code==='verified' && $sponsor->created_by===auth()->guard('admin')->id() ? 'Verify (Super Admin)' : $label }}</option>@endif
              @endforeach
            </select></label>
            <label>Reason<input type="text" name="reason" minlength="10" maxlength="500" required></label>
            <label><input type="checkbox" name="confirm" value="1" required> Confirm</label>
            <button class="btn primary">Update Sponsor</button>
          </form></div>
          @else <p class="record-note">Read-only</p> @endif
        </div>
      </div>
    </article>
    @empty<div class="empty-state">No sponsor records yet.</div>@endforelse
  </div>
  {{ $sponsors->links() }}
</section>
@elseif($area==='creatives')
  @if(auth()->guard('admin')->user()?->canPerform('advertising.manage'))
<section class="panel">
  <div class="panel-head"><div><h2>Submit creative</h2><p>Upload the advertising artwork and destination for review.</p></div></div>
  <form method="post" enctype="multipart/form-data" action="{{ route('orbit.admin.advertising.creatives.upload') }}">@csrf
    <label>Sponsor<input name="sponsor_id" list="advertising-sponsor-choices" maxlength="36" required placeholder="Sponsor UUID from directory"></label>
    <label>Headline<input type="text" name="title" maxlength="120" required></label>
    <label>Supporting text<input type="text" name="subtitle" maxlength="220" required></label>
    <label>HTTPS sponsor destination<input type="url" name="cta_url" maxlength="500" required></label>
    <label>Static approved image (JPEG, PNG or WebP)<input type="file" name="asset" accept="image/jpeg,image/png,image/webp" required></label>
    <label>Reason<input type="text" name="reason" minlength="10" maxlength="500" required></label>
    <label><input type="checkbox" name="confirm" value="1" required> Confirm private upload</label>
    <button class="btn primary">Submit Creative for Review</button>
  </form>
</section>
  @endif
<section class="panel">
  <div class="panel-head"><div><h2>Creative review queue</h2><p>Image assets are stored privately. Only reviewed exact revisions can be served; revisions invalidate campaign eligibility. Super Admins may approve their own submissions.</p></div></div>
  @include('orbit-admin.partials.advertising-filters', ['area'=>$area])

  <div class="record-list">
    @forelse($creatives as $creative)
    <article class="record-card">
      <header class="record-header"><div><h3>{{ $creative->title }}</h3><code class="record-id">{{ $creative->id }}</code></div><span class="pill {{ in_array($creative->status,['verified','approved','active'],true)?'success':(in_array($creative->status,['rejected','suspended'],true)?'danger':($creative->status==='pending'?'pending':'neutral')) }}">{{ ucfirst($creative->status) }}</span></header>
      <div class="record-body">
        <div>
          @if(auth()->guard('admin')->user()?->canPerform('advertising.review'))
          <div class="record-preview">
            <img loading="lazy" decoding="async" src="{{ route('orbit.admin.advertising.creatives.preview',['creative'=>$creative->id]) }}" alt="Advertising artwork for {{ $creative->title }}">
            <a class="btn secondary" href="{{ route('orbit.admin.advertising.creatives.preview',['creative'=>$creative->id]) }}">Review Image</a>
          </div>
          @endif
          <dl class="record-meta">
            <div><dt>Sponsor</dt><dd>{{ $creative->sponsor_name??'Unknown' }}</dd></div>
            <div><dt>Revision</dt><dd>{{ $creative->revision }}</dd></div>
            <div class="wide"><dt>Supporting text</dt><dd>{{ $creative->subtitle }}</dd></div>
            <div class="wide"><dt>Destination</dt><dd>{{ $creative->cta_url }}</dd></div>
            <div class="wide"><dt>Image</dt><dd>{{ $creative->width }} × {{ $creative->height }} · {{ $creative->mime }}</dd></div>
          </dl>
        </div>
        <div class="record-actions">
          @if($creative->status==='pending' && ($creative->submitted_by!==auth()->guard('admin')->id() || $canSelfApprove) && auth()->guard('admin')->user()?->canPerform('advertising.review'))
          <div class="record-action"><h4>Review decision</h4>
          <form method="post" action="{{ route('orbit.admin.advertising.creatives.review',['creative'=>$creative->id]) }}">@csrf
            <input type="hidden" name="revision" value="{{ $creative->revision }}">
            <label>Decision<select name="action">
               <option value="approved">Approve</option>
               @if($creative->submitted_by!==auth()->guard('admin')->id())
                 <option value="rejected">Reject</option>
               @endif
             </select></label>
            <label>Review reason<input name="reason" required minlength="10" maxlength="500"></label>
            <label><input type="checkbox" name="confirm" value="1" required> Confirm</label>
            <button class="btn primary" type="submit">Save Review</button>
          </form></div>
          @else <p class="record-note">{{ $creative->reviewed_at?'Reviewed '.$creative->reviewed_at:'Awaiting review' }}</p> @endif
          @if(auth()->guard('admin')->user()?->canPerform('advertising.manage'))
          <details class="record-action"><summary>Revise creative</summary>
            <form method="post" enctype="multipart/form-data" action="{{ route('orbit.admin.advertising.creatives.revise',['creative'=>$creative->id]) }}">@csrf
              <input type="hidden" name="sponsor_id" value="{{ $creative->sponsor_id }}">
              <label>Headline<input name="title" required maxlength="120" value="{{ $creative->title }}"></label>
              <label>Supporting text<input name="subtitle" required maxlength="220" value="{{ $creative->subtitle }}"></label>
              <label>HTTPS destination<input type="url" name="cta_url" required maxlength="500" value="{{ $creative->cta_url }}"></label>
              <label>Replacement image<input type="file" name="asset" required accept="image/jpeg,image/png,image/webp"></label>
              <label>Reason<input name="reason" required minlength="10" maxlength="500"></label>
              <label><input type="checkbox" name="confirm" value="1" required> Confirm new revision</label>
              <button class="btn secondary">Submit Revision</button>
            </form>
          </details>
          @else <p class="record-note">Read-only revision controls</p> @endif
        </div>
      </div>
    </article>
    @empty<div class="empty-state">No creative submissions.</div>@endforelse
  </div>
  {{ $creatives->links() }}
</section>
@elseif($area==='campaigns')
<section class="panel">
  <div class="panel-head"><div><h2>Campaign timezone</h2><p>Schedule and review campaigns in your local time. Orbit stores the corresponding UTC instants internally. Changing this display timezone does not change any saved campaign.</p></div></div>
  <form method="get" action="{{ route('orbit.admin.advertising.campaigns') }}" data-campaign-timezone-form>
    @foreach(['query','status','page'] as $parameter)
      @if(request()->filled($parameter))<input type="hidden" name="{{ $parameter }}" value="{{ request($parameter) }}">@endif
    @endforeach
    <label>Scheduling timezone<select name="schedule_timezone" data-campaign-timezone required>
      @foreach(\App\Modules\Advertising\Services\AdvertisingCampaignTime::zones() as $zone)
        <option value="{{ $zone }}" @selected($scheduleTimezone===$zone)>{{ $zone }}</option>
      @endforeach
    </select></label>
    <button class="btn secondary" type="submit">Apply timezone</button>
  </form>
  <p class="record-note">Current timezone: <strong>{{ $scheduleTimezone }}</strong>. If browser detection is unavailable, select your timezone here before entering campaign dates.</p>
</section>
  @if(auth()->guard('admin')->user()?->canPerform('advertising.manage'))
  @if($canSelfApprove)
    @include('orbit-admin.partials.advertising-quick-campaign')
  @endif
<section class="panel">
  @if($canSelfApprove)<details class="record-action"><summary>Advanced: create a draft only</summary>@endif
  <div class="panel-head"><div><h2>Create campaign draft</h2><p>Choose an approved creative, schedule and placements.</p></div></div>
  <form method="post" action="{{ route('orbit.admin.advertising.campaigns.create') }}">@csrf
    <label>Campaign name<input name="name" required maxlength="120"></label>
    <label>Sponsor<input name="sponsor_id" list="advertising-sponsor-choices" maxlength="36" required placeholder="Sponsor UUID from directory"></label>
    <label>Approved creative<input name="creative_id" list="advertising-creative-choices" maxlength="36" required placeholder="Creative UUID from directory"></label>
    <input type="hidden" name="schedule_timezone" value="{{ $scheduleTimezone }}">
    <label>Start ({{ $scheduleTimezone }})<input name="starts_at" type="datetime-local" step="1" required></label>
    <label>End ({{ $scheduleTimezone }})<input name="ends_at" type="datetime-local" step="1" required></label>
    <label>Priority (1–10)<input name="priority" type="number" min="1" max="10" value="5" required></label>
    <label><input type="checkbox" name="placements[]" value="home.promo"> Home promo slot</label>
    <label><input type="checkbox" name="placements[]" value="moments.promo"> Moments promo slot</label>
    <label><input type="checkbox" name="placements[]" value="map.pin"> Sponsored Map pins (verified business venue required)</label>
    <label><input type="checkbox" name="placements[]" value="person.panel"> Person panel bottom banner</label>
    <label><input type="checkbox" name="placements[]" value="stories.interstitial"> Sponsored Story between stories</label>
    <label>Reason<input name="reason" required minlength="10" maxlength="500"></label>
    <label><input type="checkbox" name="confirm" value="1" required> Confirm draft creation</label>
    <button class="btn primary">Create Campaign Draft</button>
  </form>
  @if($canSelfApprove)</details>@endif
</section>
  @endif
<section class="panel">
  <div class="panel-head"><div><h2>Campaign management</h2><p>Super Admins approve once: future campaigns are scheduled automatically, current campaigns become active, and delivery stops at the end date. Other administrators must submit drafts for independent review. Active status never bypasses the verified sponsor, approved creative, schedule, domain or placement gates.</p></div></div>
  @include('orbit-admin.partials.advertising-filters', ['area'=>$area])

  <div class="record-list">
    @forelse($campaigns as $campaign)
    <article class="record-card">
      <header class="record-header"><div><h3>{{ $campaign->name }}</h3><code class="record-id">{{ $campaign->id }}</code></div><span class="pill {{ in_array($campaign->status,['verified','approved','active'],true)?'success':(in_array($campaign->status,['rejected','suspended'],true)?'danger':(in_array($campaign->status,['pending','scheduled'],true)?'pending':'neutral')) }}">{{ ucfirst($campaign->status) }}</span></header>
      <div class="record-body">
        <dl class="record-meta">
          <div><dt>Sponsor</dt><dd>{{ $campaign->sponsor_name }}</dd></div>
          <div><dt>Priority</dt><dd>{{ $campaign->priority }}</dd></div>
          <div class="wide"><dt>Creative</dt><dd>{{ $campaign->creative_title??'Unavailable' }} (r{{ $campaign->creative_revision }})</dd></div>
          <div><dt>Starts ({{ $scheduleTimezone }})</dt><dd>{{ \App\Modules\Advertising\Services\AdvertisingCampaignTime::display($campaign->starts_at,$scheduleTimezone) }}</dd></div>
          <div><dt>Ends ({{ $scheduleTimezone }})</dt><dd>{{ \App\Modules\Advertising\Services\AdvertisingCampaignTime::display($campaign->ends_at,$scheduleTimezone) }}</dd></div>
          <div><dt>Campaign revision</dt><dd>{{ $campaign->revision }}</dd></div>
          <div><dt>Placements</dt><dd>{{ ($campaignPlacements->get($campaign->id)??collect())->pluck('placement_key')->implode(', ') ?: 'None' }}</dd></div>
        </dl>
        <div class="record-actions">
        @php
          $states=\App\Modules\Advertising\Services\AdvertisingPolicy::campaignNextStates($campaign->status,$canSelfApprove);
          $allowed=array_filter($states,
            fn($next)=>($next!=='approved' || $campaign->created_by!==auth()->guard('admin')->id() || $canSelfApprove) && auth()->guard('admin')->user()?->canPerform(in_array($next,['approved','rejected'],true)?'advertising.review':'advertising.manage'));
        @endphp
        @if($allowed)
        <div class="record-action"><h4>Campaign status</h4>
        @if(in_array($campaign->status,['draft','pending'],true) && $canSelfApprove)
          <p class="record-note">As Super Admin, approve this draft once. Its start and end dates control automatic scheduling, activation and completion.</p>
        @endif
        <form method="post" action="{{ route('orbit.admin.advertising.campaigns.transition',['campaign'=>$campaign->id]) }}">@csrf
          <input type="hidden" name="revision" value="{{ $campaign->revision }}">
          <label>Next state<select name="status">
            @foreach($allowed as $next)<option value="{{ $next }}">{{ $next==='approved' && $canSelfApprove?'Approve':($campaign->status==='paused' && $next==='active'?'Resume':ucfirst($next)) }}</option>@endforeach
          </select></label>
          <label>Reason<input name="reason" minlength="10" maxlength="500" required></label>
          <label><input type="checkbox" name="confirm" value="1" required> Confirm change</label>
          <button class="btn primary">Transition</button>
        </form></div>
        @else <p class="record-note">No actions available</p> @endif
        @if($campaign->status!=='archived' && auth()->guard('admin')->user()?->canPerform('advertising.manage'))
          <details class="record-action"><summary>Edit Campaign (resets approval)</summary>
          <form method="post" action="{{ route('orbit.admin.advertising.campaigns.edit',['campaign'=>$campaign->id]) }}">@csrf
            <input type="hidden" name="revision" value="{{ $campaign->revision }}">
            <label>Name<input name="name" required maxlength="120" value="{{ $campaign->name }}"></label>
            <label>Sponsor<input name="sponsor_id" list="advertising-sponsor-choices" maxlength="36" required value="{{ $campaign->sponsor_id }}" placeholder="Sponsor UUID from directory"></label>
            <label>Approved creative<input name="creative_id" list="advertising-creative-choices" maxlength="36" required value="{{ $campaign->creative_id }}" placeholder="Creative UUID from directory"></label>
            <input type="hidden" name="schedule_timezone" value="{{ $scheduleTimezone }}">
            <label>Start ({{ $scheduleTimezone }})<input name="starts_at" type="datetime-local" step="1" value="{{ \App\Modules\Advertising\Services\AdvertisingCampaignTime::display($campaign->starts_at,$scheduleTimezone,'Y-m-d\\TH:i:s') }}" required></label>
            <label>End ({{ $scheduleTimezone }})<input name="ends_at" type="datetime-local" step="1" value="{{ \App\Modules\Advertising\Services\AdvertisingCampaignTime::display($campaign->ends_at,$scheduleTimezone,'Y-m-d\\TH:i:s') }}" required></label>
            <label>Priority<input name="priority" type="number" min="1" max="10" required value="{{ $campaign->priority }}"></label>
            <label><input type="checkbox" name="placements[]" value="home.promo" @checked(($campaignPlacements->get($campaign->id)??collect())->contains("placement_key","home.promo"))> Home promo</label>
            <label><input type="checkbox" name="placements[]" value="moments.promo" @checked(($campaignPlacements->get($campaign->id)??collect())->contains("placement_key","moments.promo"))> Moments promo</label>
            <label><input type="checkbox" name="placements[]" value="map.pin" @checked(($campaignPlacements->get($campaign->id)??collect())->contains("placement_key","map.pin"))> Map pin</label>
            <label><input type="checkbox" name="placements[]" value="person.panel" @checked(($campaignPlacements->get($campaign->id)??collect())->contains("placement_key","person.panel"))> Person panel</label>
            <label><input type="checkbox" name="placements[]" value="stories.interstitial" @checked(($campaignPlacements->get($campaign->id)??collect())->contains("placement_key","stories.interstitial"))> Stories</label>
            <label>Reason<input name="reason" required minlength="10" maxlength="500"></label>
            <label><input type="checkbox" name="confirm" value="1" required> Invalidate approval and save new draft</label>
            <button class="btn secondary">Save Revised Campaign</button>
          </form></details>
        @endif
        </div>
      </div>
    </article>
    @empty<div class="empty-state">No campaigns created.</div>@endforelse
  </div>
  {{ $campaigns->links() }}
</section>
@elseif($area==='placements')
<section class="panel">
  <div class="panel-head"><div><h2>Placement allowlist &amp; frequency policy</h2><p>Only the two approved UI component types may be configured. Actual delivery also requires the independently approved environment flags.</p></div></div>
  <div class="record-list">
    @forelse($slots as $slot)
    <article class="record-card">
      <header class="record-header"><div><h3>{{ $slot->key }}</h3><p class="record-note">{{ $slot->component_name }} / Sponsored</p></div><span class="pill {{ $slot->enabled?'success':'neutral' }}">{{ $slot->enabled?'Enabled':'Disabled' }}</span></header>
      <div class="record-body">
        <dl class="record-meta">
          <div><dt>Daily decisions</dt><dd>{{ $slot->daily_decision_cap??'Unset' }}</dd></div>
          <div><dt>Daily impressions</dt><dd>{{ $slot->daily_impression_cap??'Unset' }}</dd></div>
          <div><dt>Rule revision</dt><dd>{{ $slot->rule_version }}</dd></div>
        </dl>
        <div class="record-actions">
        @if(auth()->guard('admin')->user()?->canPerform('advertising.manage'))
        <div class="record-action"><h4>Placement controls</h4>
        <form method="post" action="{{ route('orbit.admin.advertising.placements.control',['placement'=>$slot->key]) }}">@csrf
          <input name="rule_version" type="hidden" value="{{ $slot->rule_version }}">
          <label>Status<select name="enabled"><option value="0">Disabled</option><option value="1" @selected($slot->enabled)>Enabled (only if approved)</option></select></label>
          <label>Daily decisions cap<input type="number" name="daily_decision_cap" min="1" max="{{ config('orbit_advertising.max_cap_per_day') }}" value="{{ $slot->daily_decision_cap }}"></label>
          <label>Daily impressions cap<input type="number" name="daily_impression_cap" min="1" max="{{ config('orbit_advertising.max_cap_per_day') }}" value="{{ $slot->daily_impression_cap }}"></label>
          <label>Policy justification<input name="reason" minlength="10" maxlength="500" required></label>
          <label><input type="checkbox" name="confirm" value="1" required> Confirm controls</label>
          <button class="btn primary">Save Placement</button>
        </form></div>
        @else <p class="record-note">Read-only</p> @endif
        </div>
      </div>
    </article>
    @empty<div class="empty-state">No placement records.</div>@endforelse
  </div>
</section>
@elseif($area==='analytics')
<section class="panel">
  <div class="panel-head"><div><h2>Aggregate performance</h2><p>Counts are produced only from signed, accepted measurement receipts. No individual member logs, identifiers, device information or location data.</p></div></div>
  @include('orbit-admin.partials.advertising-filters', ['area'=>$area])

  <div class="stat-grid">
    <article class="stat-card"><span class="stat-label">Verified impressions</span><strong>{{ number_format($counts['impressions']) }}</strong></article>
    <article class="stat-card"><span class="stat-label">Verified clicks</span><strong>{{ number_format($counts['clicks']) }}</strong></article>
  </div>
  <div class="table-scroll"><table><thead><tr><th>DAY (UTC)</th><th>CAMPAIGN REF</th><th>PLACEMENT</th><th>IMPRESSIONS</th><th>CLICKS</th></tr></thead>
  <tbody>@forelse($daily as $entry)
    <tr><td>{{ $entry->day_utc }}</td><td><code>{{ substr($entry->campaign_id,0,8) }}…</code></td>
      <td>{{ $entry->placement_key }}</td><td>{{ number_format($entry->impressions) }}</td><td>{{ number_format($entry->clicks) }}</td></tr>
  @empty<tr><td colspan="5">No signed measurement events accepted.</td></tr>@endforelse</tbody></table></div>
  {{ $daily->links() }}
</section>
@elseif($area==='audits')
<section class="panel">
  <div class="panel-head"><div><h2>Administrative audit trail</h2><p>Restricted to advertising.audit. All mutations retain actor, subject, reason, previous state and new state.</p></div></div>
  @include('orbit-admin.partials.advertising-filters', ['area'=>$area])

  <div class="table-scroll"><table><thead><tr><th>WHEN</th><th>ACTOR</th><th>ACTION</th><th>SUBJECT</th><th>OLD</th><th>NEW</th><th>REASON</th></tr></thead>
    <tbody>@forelse($audits as $audit)
      <tr><td>{{ $audit->created_at }}</td><td>@if($audit->action==='campaign.calendar') System (authorized by <code>{{ substr($audit->admin_id,0,8) }}…</code>) @else <code>{{ substr($audit->admin_id,0,8) }}…</code> @endif</td>
        <td>{{ $audit->action }}</td><td>{{ $audit->subject_type }} / {{ $audit->subject_id }}</td>
        <td>{{ $audit->old_state??'—' }}</td><td>{{ $audit->new_state??'—' }}</td>
        <td>{{ $audit->reason }}</td></tr>
    @empty<tr><td colspan="7">No advertising administration changes.</td></tr>@endforelse</tbody></table></div>
  {{ $audits->links() }}
</section>
@endif
@endif
@endsection
