<?php

return [
    'telemetry_enabled' => env('APP_ENV') !== 'testing',
    'directory' => storage_path('app/private/system-health'),
    'disk_path' => storage_path(),
    'stale_minutes' => 15,
    'api_stale_minutes' => 1440,
    'retention_days' => 30,
    'worker_connections' => ['default' => null, 'chatbot' => 'chatbot'],
    'notifications' => [
        'enabled' => env('SYSTEM_HEALTH_NOTIFICATIONS_ENABLED', false),
        'email' => env('SYSTEM_HEALTH_ADMIN_EMAIL'),
        'repeat_minutes' => env('SYSTEM_HEALTH_REPEAT_MINUTES', 60),
        'locale' => env('SYSTEM_HEALTH_NOTIFICATION_LOCALE'),
    ],
    'thresholds' => [
        'disk' => ['warning' => 80, 'critical' => 90],
        'heartbeat_minutes' => ['warning' => 12, 'critical' => 25],
        'response_ms' => ['warning' => 500, 'critical' => 1500],
        'external_ms' => ['warning' => 5000, 'critical' => 15000],
        'error_percent' => ['warning' => 1, 'critical' => 5],
    ],
];
