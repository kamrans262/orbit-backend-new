<?php
return [
    // Online encrypted messaging is enabled by default at the owner's request.
    // Independent certification is a separate status, not an activation flag.
    'enabled'=>(bool) env('ORBIT_MESSAGING_ENABLED',true),
    'https_enabled'=>true,
    'online_encryption_enabled'=>(bool)env('ORBIT_MESSAGING_ONLINE_ENCRYPTION_ENABLED',true),
    'pilot_enabled'=>(bool)env('ORBIT_MESSAGING_PILOT_ENABLED',false),
    'pilot_user_ids'=>array_values(array_filter(array_map('trim',explode(',',(string)env('ORBIT_MESSAGING_PILOT_USER_IDS',''))))),
    // Independent review status and certified-only Relay gate. Do not claim
    // certification merely because the owner enables online messaging.
    'e2ee_client_verified'=>(bool) env(
        'ORBIT_MESSAGING_E2EE_CLIENT_VERIFIED',false),
    // Certified protocol list. The online candidate gate separately permits
    // only the same pinned Olm/Megolm protocol.
    'approved_protocols'=>(bool)env('ORBIT_MESSAGING_E2EE_CLIENT_VERIFIED',false)
        ?['orbit-m13-olm-megolm-v1']:[],
    'realtime_enabled'=>false, // Hostinger Redis/WSS not provisioned
    'push_enabled'=>false, // Firebase credentials not provisioned
    'typing_http_enabled'=>true,
    'typing_cache_store'=>env('ORBIT_MESSAGING_TYPING_STORE',
        env('APP_ENV')==='testing' ? 'array' : 'orbit_ephemeral'),
    // Same-account approved-device transfer is enabled by default; emergency override remains available.
    'history_transfer_enabled'=>(bool)env('ORBIT_CHAT_HISTORY_TRANSFER_ENABLED',true),
    'max_envelope_bytes'=>32768,
    'max_header_bytes'=>4096,
    'max_message_devices'=>128,
    'max_direct_devices'=>12,
    'max_one_time_prekeys'=>100,
    'page_max'=>100,
    'sync_max'=>200,
    'undelivered_retention_days'=>30,
    'per_minute_send'=>45,
];
