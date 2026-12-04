<?php

return [
    'orientation_provider' => env('ONBOARDING_ORIENTATION_PROVIDER', 'youtube'),
    'orientation_version' => env('ONBOARDING_ORIENTATION_VERSION', 'youtube-5F9Ys0z9i0Q-v1'),
    'orientation_duration_seconds' => (int) env('ONBOARDING_ORIENTATION_DURATION_SECONDS', 1507),
    'orientation_youtube_video_id' => env('ONBOARDING_ORIENTATION_YOUTUBE_VIDEO_ID', '5F9Ys0z9i0Q'),
    'orientation_storage_disk' => env('ONBOARDING_ORIENTATION_STORAGE_DISK', 'private'),
    'orientation_storage_key' => env('ONBOARDING_ORIENTATION_STORAGE_KEY'),
    'orientation_sha256' => env('ONBOARDING_ORIENTATION_SHA256'),
    'orientation_max_playback_rate' => (float) env('ONBOARDING_ORIENTATION_MAX_PLAYBACK_RATE', 2.0),
    'orientation_max_heartbeat_seconds' => 30,
];
