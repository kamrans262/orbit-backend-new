<?php
namespace App\Modules\Messaging\Services;

/** Online activation is separate from independent certification. */
final class MessagingReleaseGate
{
    public static function certified(): bool
    {
        return config('orbit_messaging.e2ee_client_verified')===true;
    }
    public static function onlineEnabled(): bool
    {
        return config('orbit_messaging.enabled')===true
            && config('orbit_messaging.online_encryption_enabled')===true;
    }
    public static function pilotMode(): bool
    {
        return !self::certified() && !self::onlineEnabled() && config('orbit_messaging.pilot_enabled')===true;
    }
    public static function pilotFor(string $user): bool
    {
        if(!self::pilotMode())return false;
        $ids=(array)config('orbit_messaging.pilot_user_ids',[]);
        $ids=array_values(array_unique(array_filter($ids,fn($id)=>is_string($id)
            && \Illuminate\Support\Str::isUuid($id))));
        return count($ids)>=2 && in_array($user,$ids,true);
    }
    public static function inScope(string $user): bool
    {
        return !self::pilotMode() || self::pilotFor($user);
    }
    public static function protocols(string $user): array
    {
        if(config('orbit_messaging.enabled')!==true)return [];
        if(self::certified())return array_values((array)config('orbit_messaging.approved_protocols',[]));
        return self::onlineEnabled()||self::pilotFor($user)?['orbit-m13-olm-megolm-v1']:[];
    }
    public static function assertProtocol(string $user,string $protocol): void
    {
        $allowed=self::protocols($user);
        abort_unless($allowed!==[],503,'Encrypted messaging is not approved for this account.');
        abort_unless(in_array($protocol,$allowed,true),422,'Unapproved encryption protocol.');
    }
}
