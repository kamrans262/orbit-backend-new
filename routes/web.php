<?php

use Illuminate\Support\Facades\Route;

// Use the existing protected, role-aware admin entry point for the bare domain.
Route::get('/', function () {
    return redirect()->route('orbit.admin.landing')
        ->header('Cache-Control', 'private, no-store');
});

// Browser fallback for a short-lived, single-use M4 friend invite.
// Actual token redemption ALWAYS happens through an authenticated mobile API.
Route::get('/invite/friend/{token}', function (string $token) {
    abort_unless(preg_match('/^[A-Za-z0-9_-]{43}$/D', $token), 404);
    return response()->view('orbit-social.friend-invite', ['token' => $token])
        ->header('Cache-Control', 'no-store, private')
        ->header('Referrer-Policy', 'no-referrer')
        ->header('X-Robots-Tag', 'noindex, nofollow')
        ->header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'");
})->where('token', '[A-Za-z0-9_-]{43}')->name('orbit.social.invite');

// Circle invitations are recipient-bound and require verified mobile sign-in;
// the website only offers manual opening, never membership or secret lookup.
Route::get('/invite/circle/{token}', function (string $token) {
    abort_unless(preg_match('/^[A-Za-z0-9]{40}$/D', $token),404);
    return response()->view('orbit-social.circle-invite',['token'=>$token])
        ->header('Cache-Control','private, no-store')
        ->header('Referrer-Policy','no-referrer')
        ->header('X-Robots-Tag','noindex, nofollow')
        ->header('Content-Security-Policy',"default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'");
})->where('token','[A-Za-z0-9]{40}')->name('orbit.circle.invite');

// A Moment reference is not a grant. This page is identical for valid UUIDs,
// including nonexistent and revoked Moments; never look up private metadata.
Route::get('/moment/{moment}', function (string $moment) {
    return response()->view('orbit-social.moment-link', ['moment'=>$moment])
        ->header('Cache-Control','private, no-store')
        ->header('Referrer-Policy','no-referrer')
        ->header('X-Robots-Tag','noindex, nofollow')
        ->header('Content-Security-Policy',"default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'");
})->whereUuid('moment')->name('orbit.moment.link');

// Public app association files contain ONLY signed-app identifiers, not user data.
// Fail closed until release engineering configures the verified native app IDs.
Route::get('/.well-known/apple-app-site-association', function () {
    $appId = trim((string) config('orbit_social.ios_app_id'));
    abort_unless((bool) preg_match('/^[A-Z0-9]{10}\.[A-Za-z0-9.-]+$/D', $appId), 404);
    return response()->json([
        'applinks' => [
            'details' => [[
                'appIDs' => [$appId],
                'components' => [
                    ['/' => '/invite/friend/*', 'comment' => 'Orbit friend invitations'],
                    ['/' => '/invite/circle/*', 'comment' => 'Orbit Circle invitations'],
                    ['/' => '/moment/*', 'comment' => 'Authenticated Orbit Moment references'],
                ],
            ]],
        ],
    ])->header('Content-Type', 'application/json')
      ->header('Cache-Control', 'public, max-age=3600');
});
Route::get('/.well-known/assetlinks.json', function () {
    $package = trim((string) config('orbit_social.android_package'));
    $fingerprint = trim((string) config('orbit_social.android_sha256'));
    abort_unless((bool) preg_match('/^[A-Za-z][A-Za-z0-9_.]+$/D', $package)
        && (bool) preg_match('/^([0-9A-F]{2}:){31}[0-9A-F]{2}$/iD', $fingerprint), 404);
    return response()->json([[
        'relation' => ['delegate_permission/common.handle_all_urls'],
        'target' => ['namespace' => 'android_app', 'package_name' => $package,
            'sha256_cert_fingerprints' => [strtoupper($fingerprint)]],
    ]])->header('Cache-Control', 'public, max-age=3600');
});

// Dedicated browser-only admin routes; no consumer API session reuse.
require __DIR__.'/admin.php';
