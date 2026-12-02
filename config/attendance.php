<?php

return [
    'timezone' => env('ATTENDANCE_TIMEZONE', 'Asia/Jakarta'),
    'default_radius_m' => (int) env('ATTENDANCE_RADIUS_M', 100),
    'geofence_enabled' => filter_var(env('ATTENDANCE_GEOFENCE_ENABLED', true), FILTER_VALIDATE_BOOL),
    'default_clock_in' => env('ATTENDANCE_DEFAULT_CLOCK_IN', '07:45'),
    'default_clock_out' => env('ATTENDANCE_DEFAULT_CLOCK_OUT', '16:00'),
    'max_import_rows' => (int) env('ATTENDANCE_MAX_IMPORT_ROWS', 100000),
];
