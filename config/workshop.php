<?php

return [
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
    'public_track_url' => rtrim(env('PUBLIC_TRACK_BASE_URL', env('PUBLIC_TRACK_URL', '')), '/'),
    'repair_durations' => [
        'instant' => (int) env('INSTANT_REPAIR_MINUTES', 240),
        'standard' => (int) env('STANDARD_REPAIR_MINUTES', 1440),
    ],
];
