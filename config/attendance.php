<?php

return [
    'timezone' => env('ATTENDANCE_TIMEZONE', 'Asia/Jakarta'),
    'default_radius_m' => (int) env('ATTENDANCE_RADIUS_M', 100),
    'geofence_enabled' => filter_var(env('ATTENDANCE_GEOFENCE_ENABLED', true), FILTER_VALIDATE_BOOL),
    'default_clock_in' => env('ATTENDANCE_DEFAULT_CLOCK_IN', '07:45'),
    'default_clock_out' => env('ATTENDANCE_DEFAULT_CLOCK_OUT', '16:00'),
    'request_attachment_max_kb' => 5120,
    // 1 = Senin ... 7 = Minggu (ISO weekday).
    'weekly_schedule' => [
        1 => ['start' => '07:45', 'end' => '16:00'],
        2 => ['start' => '07:45', 'end' => '16:00'],
        3 => ['start' => '07:45', 'end' => '16:00'],
        4 => ['start' => '07:45', 'end' => '16:00'],
        5 => ['start' => '07:45', 'end' => '16:00'],
        6 => ['start' => '07:45', 'end' => '12:00'],
        7 => null,
    ],
    // Imports are deliberately bounded because spreadsheet readers can use
    // several times the size of the uploaded file in PHP memory.
    'max_import_rows' => (int) env('ATTENDANCE_MAX_IMPORT_ROWS', 10000),
    'import_chunk_size' => (int) env('ATTENDANCE_IMPORT_CHUNK_SIZE', 250),
    'import_max_columns' => (int) env('ATTENDANCE_IMPORT_MAX_COLUMNS', 64),
    'import_max_xlsx_kb' => (int) env('ATTENDANCE_IMPORT_MAX_XLSX_KB', 5120),
    'import_max_csv_kb' => (int) env('ATTENDANCE_IMPORT_MAX_CSV_KB', 10240),
    'report_memory_limit' => env('ATTENDANCE_REPORT_MEMORY_LIMIT', '512M'),
    // XLSX exports keep the workbook in memory while PhpSpreadsheet writes it.
    // 512M keeps multi-week reports fast without a slow SQLite cell cache.
    'export_memory_limit' => env('ATTENDANCE_EXPORT_MEMORY_LIMIT', '512M'),
    'export_timeout' => (int) env('ATTENDANCE_EXPORT_TIMEOUT', 180),
    // Similarity percentage returned by the server-side YuNet + SFace matcher.
    'face_match_threshold' => (float) env('ATTENDANCE_FACE_MATCH_THRESHOLD', 50),
    'face_python' => env('ATTENDANCE_FACE_PYTHON', 'python3'),
    'face_models_path' => env('ATTENDANCE_FACE_MODELS_PATH', storage_path('app/face-models')),
    'face_process_timeout' => (int) env('ATTENDANCE_FACE_PROCESS_TIMEOUT', 15),
    'face_capture_max_bytes' => (int) env('ATTENDANCE_FACE_CAPTURE_MAX_BYTES', 1200000),
];
