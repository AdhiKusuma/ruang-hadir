<?php

return [
    'rp_name' => env('PASSKEY_RP_NAME', 'Ruang Hadir'),
    'rp_id' => env('PASSKEY_RP_ID'),
    'timeout' => (int) env('PASSKEY_TIMEOUT', 120),
];
