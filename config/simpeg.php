<?php

return [
    // Enable only where the SIMPEG connection contains current personnel data.
    'sync_offices_enabled' => (bool) env('SIMPEG_SYNC_OFFICES_ENABLED', false),
];
