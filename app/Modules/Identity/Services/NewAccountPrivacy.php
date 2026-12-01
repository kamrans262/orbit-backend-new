<?php

namespace App\Modules\Identity\Services;

use Illuminate\Support\Facades\DB;

/** Initial settings for newly registered accounts only; never runs at login.
 * A preference permits a future reviewed share but does not create consent,
 * request OS permissions, collect GPS or publish a location sample.
 */
final class NewAccountPrivacy
{
    public static function initialize(string $user): void
    {
        DB::table('orbit_user_preferences')->insertOrIgnore([
            'user_id'=>$user,
            'privacy'=>json_encode([
                'location_visibility'=>'Everyone',
                'location_activity'=>'Active',
                'location_sharing_enabled'=>true,
                'ghost_mode_enabled'=>false,
                'presence_visibility'=>'Nobody',
                'activity_visibility'=>'Nobody',
                'ping_eligibility'=>'Nobody',
                'message_eligibility'=>'My Circle',
                'moment_default_audience'=>'Nobody',
                'read_receipts_enabled'=>false,
            ],JSON_THROW_ON_ERROR),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
    }
}
