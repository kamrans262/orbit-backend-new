<?php

// M20 is a stand-alone, first-party sponsorship service. First-party delivery
// is enabled by default; individual placements and campaigns still require
// explicit admin configuration.
return [
    'enabled' => (bool) env('ORBIT_M20_ADVERTISING_ENABLED', true),
    // Five client-specified placements. All are disabled in the DB until reviewed.
    'slots' => ['home.promo', 'map.pin', 'person.panel', 'moments.promo', 'stories.interstitial'],
    'cadence' => [
        'home_per_open' => 1, 'map_max_pins' => 3, 'person_per_open' => 1,
        'moments_every' => 4, 'stories_every' => 2, 'stories_max_per_day' => 8,
        'story_image_seconds' => 6, 'story_video_seconds' => 15,
    ],
    'google_fallback_enabled' => false, // Requires provider IDs, consent and acceptance.
    'rewarded_video_enabled' => false, // Requires separate Google/Unity approval.
    'excluded_screens' => ['chat','sos','check_in','sign_up','settings','notifications','widgets'],
    'home_safety_suppression' => true,
    'asset_max_bytes' => 4 * 1024 * 1024,
    'image_mimes' => ['image/jpeg', 'image/png', 'image/webp'],
    'max_width' => 2400,
    'max_height' => 2400,
    'min_width' => 300,
    'min_height' => 100,
    'decision_minutes' => 10,
    'asset_minutes' => 3,
    'max_cap_per_day' => 20, // Validation ceiling, NOT an activated policy.
    'retention_approved' => (bool) env('ORBIT_M20_RETENTION_APPROVED', true),
    'age_protection_approved' => (bool) env('ORBIT_M20_AGE_POLICY_APPROVED', true),
    'minimum_visible_ms' => env('ORBIT_M20_MIN_VISIBLE_MS') === null
        ? 1000 : (int)env('ORBIT_M20_MIN_VISIBLE_MS'),
    'viewability_approved' => (bool) env('ORBIT_M20_VIEWABILITY_APPROVED', true),
    'privacy_approved' => (bool) env('ORBIT_M20_PRIVACY_POLICY_APPROVED', true),
];
