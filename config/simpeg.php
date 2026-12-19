<?php

return [
    // Enable only where the SIMPEG connection contains current personnel data.
    'sync_offices_enabled' => (bool) env('SIMPEG_SYNC_OFFICES_ENABLED', false),
    // Confirmed reporting fallback; a matching SIMPEG master takes priority.
    'report_unit_fallbacks' => [
        '111-013' => [
            'office_code' => '000000',
            'job' => 'Staf Analis Kredit dan Appraisal',
            'unit' => 'Divisi Pemasaran',
            'level' => 'Staf',
        ],
    ],
];
