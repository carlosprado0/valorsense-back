<?php

return [
    'henrik' => [
        'base_url' => env('HENRIK_BASE_URL', 'https://api.henrikdev.xyz'),
        'key' => env('HENRIK_API_KEY'),
        'timeout' => (int) env('HENRIK_TIMEOUT', 20),
        'log_retention_days' => (int) env('HENRIK_LOG_RETENTION_DAYS', 90),
        'requests_per_minute' => (int) env('HENRIK_REQUESTS_PER_MINUTE', 10),
        'connect_timeout' => (int) env('HENRIK_CONNECT_TIMEOUT', 5),
    ],
    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL'),
        'prompt_version' => env('GEMINI_COACH_PROMPT_VERSION', 'v1'),
    ],
];
