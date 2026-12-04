<?php

return [
    'orientation_version' => env('ONBOARDING_ORIENTATION_VERSION'),
    'orientation_duration_seconds' => (int) env('ONBOARDING_ORIENTATION_DURATION_SECONDS', 0),
    'orientation_storage_disk' => env('ONBOARDING_ORIENTATION_STORAGE_DISK', 'private'),
    'orientation_storage_key' => env('ONBOARDING_ORIENTATION_STORAGE_KEY'),
    'orientation_sha256' => env('ONBOARDING_ORIENTATION_SHA256'),
    'orientation_max_playback_rate' => 1.0,
    'orientation_max_heartbeat_seconds' => 30,
];
