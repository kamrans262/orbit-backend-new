@php
  $quickOld=fn($key,$default=null)=>old('quick_campaign')?old($key,$default):$default;
  $localNow=now($scheduleTimezone);
@endphp
<section class="panel">
  <div class="panel-head"><div><h2>Create &amp; launch campaign</h2><p>Everything in one place. Select an existing sponsor or add a new one, choose artwork, set the schedule and confirm once.</p></div></div>
  <form method="post" enctype="multipart/form-data" action="{{ route('orbit.admin.advertising.campaigns.quick') }}" data-quick-campaign>
    @csrf
    <input type="hidden" name="quick_campaign" value="1">
    <input type="hidden" name="schedule_timezone" value="{{ $scheduleTimezone }}">
    <div class="record-action">
      <h4>1. Campaign &amp; sponsor</h4>
      <div class="form-grid">
        <label>Campaign name<input name="name" maxlength="120" required value="{{ $quickOld('name') }}" placeholder="e.g. Summer coffee promotion"></label>
        <label>Sponsor<select name="sponsor_mode" data-sponsor-mode required>
          <option value="existing" @selected($quickOld('sponsor_mode',$quickSponsors->isEmpty()?'new':'existing')==='existing')>Use existing verified sponsor</option>
          <option value="new" @selected($quickOld('sponsor_mode',$quickSponsors->isEmpty()?'new':'existing')==='new')>Create new sponsor</option>
        </select></label>
      </div>
      <div data-sponsor-fields="existing">
        <label>Choose sponsor<select name="sponsor_id" data-sponsor-select data-required>
          <option value="">Select sponsor</option>
          @foreach($quickSponsors as $sponsor)
            <option value="{{ $sponsor->id }}" @selected($quickOld('sponsor_id')===$sponsor->id)>{{ $sponsor->display_name }} — {{ $sponsor->approved_domain }}</option>
          @endforeach
        </select></label>
      </div>
      <div class="form-grid" data-sponsor-fields="new">
        <label>Sponsor display name<input name="display_name" maxlength="150" minlength="2" data-required value="{{ $quickOld('display_name') }}"></label>
        <label>Legal business name<input name="legal_name" maxlength="180" minlength="2" data-required value="{{ $quickOld('legal_name') }}"></label>
        <label>Website domain<input name="approved_domain" maxlength="190" data-required value="{{ $quickOld('approved_domain') }}" placeholder="example.com"></label>
        <label>Contact email (optional)<input type="email" name="contact" maxlength="190" value="{{ $quickOld('contact') }}"></label>
      </div>
    </div>
    <div class="record-action">
      <h4>2. Advertisement</h4>
      <label>Artwork<select name="creative_mode" data-creative-mode required>
        <option value="new" @selected($quickOld('creative_mode','new')==='new')>Upload new advertisement</option>
        <option value="existing" @selected($quickOld('creative_mode')==='existing')>Reuse approved advertisement</option>
      </select></label>
      <div data-creative-fields="existing">
        <label>Choose advertisement<select name="creative_id" data-creative-select data-required>
          <option value="">Select approved artwork</option>
          @foreach($quickCreatives as $creative)
            <option value="{{ $creative->id }}" data-sponsor="{{ $creative->sponsor_id }}" @selected($quickOld('creative_id')===$creative->id)>{{ $creative->title }} — {{ $creative->sponsor_name }} (r{{ $creative->revision }})</option>
          @endforeach
        </select></label>
      </div>
      <div class="form-grid" data-creative-fields="new">
        <label>Advertisement title<input name="title" minlength="2" maxlength="120" data-required value="{{ $quickOld('title') }}"></label>
        <label>Description<input name="subtitle" maxlength="220" data-required value="{{ $quickOld('subtitle') }}"></label>
        <label>Destination link<input type="url" name="cta_url" maxlength="500" data-required value="{{ $quickOld('cta_url') }}" placeholder="https://example.com/promo"></label>
        <label>Advertisement image<input type="file" name="asset" accept="image/jpeg,image/png,image/webp" data-required></label>
        <p class="record-note span2">JPEG, PNG or WebP, up to {{ config('orbit_advertising.asset_max_bytes')/1048576 }} MB. Minimum {{ config('orbit_advertising.min_width') }} × {{ config('orbit_advertising.min_height') }} px; maximum {{ config('orbit_advertising.max_width') }} × {{ config('orbit_advertising.max_height') }} px. The link must use HTTPS on the sponsor's domain.</p>
      </div>
    </div>
    <div class="record-action">
      <h4>3. Schedule &amp; placement</h4>
      <div class="form-grid">
        <label>Start ({{ $scheduleTimezone }})<input type="datetime-local" name="starts_at" step="1" required value="{{ $quickOld('starts_at',$localNow->format('Y-m-d\TH:i:00')) }}"></label>
        <label>End ({{ $scheduleTimezone }})<input type="datetime-local" name="ends_at" step="1" required value="{{ $quickOld('ends_at',$localNow->copy()->addDays(7)->format('Y-m-d\TH:i:00')) }}"></label>
        <label>Priority (1–10)<input type="number" name="priority" min="1" max="10" required value="{{ $quickOld('priority',5) }}"></label>
      </div>
      <p class="record-note">Where should this advertisement appear?</p>
      @foreach(['home.promo'=>'Home','moments.promo'=>'Moments'] as $key=>$label)
        @php $slot=$quickSlots->get($key); $slotReady=$slot && $slot->enabled && $slot->daily_decision_cap>0 && $slot->daily_impression_cap>0; @endphp
        <label><input type="checkbox" name="placements[]" value="{{ $key }}" @checked(in_array($key,(array)$quickOld('placements',[]),true))> {{ $label }} — {{ $slotReady?'Enabled':'Delivery disabled' }}</label>
      @endforeach
      @unless($quickDeliveryAvailable)<p class="admin-guidance">Global delivery is currently blocked. Campaigns can be scheduled, but will not serve until the environment approvals are present.</p>@endunless
      <p class="record-note">Placement and privacy controls are unchanged. Disabled placements will not serve.</p>
    </div>
    <div class="record-action">
      <h4>4. Confirm &amp; launch</h4>
      <label>Reason<input name="reason" minlength="10" maxlength="500" required value="{{ $quickOld('reason') }}" placeholder="e.g. Approved sponsor promotion"></label>
      <label><input type="checkbox" name="confirm" value="1" required> I verify any new sponsor and approve the advertisement, destination and campaign schedule.</label>
      <p class="record-note">New records are verified and approved under your Super Admin account. The campaign becomes active now or starts automatically at the scheduled time. All approvals are audited.</p>
      <button class="btn primary" type="submit">Create &amp; Launch Campaign</button>
    </div>
  </form>
</section>
