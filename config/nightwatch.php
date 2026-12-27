<?php

return [
    'enabled' => env('APP_ENV') !== 'testing' && env('NIGHTWATCH_ENABLED', filled(env('NIGHTWATCH_TOKEN'))),
    'server' => env('NIGHTWATCH_SERVER', 'portfolio'),
    'capture_exception_source_code' => false,
    'capture_request_payload' => false,

    'sampling' => [
        'requests' => 1.0,
        'commands' => 1.0,
        'exceptions' => 1.0,
        'scheduled_tasks' => 1.0,
    ],

    'filtering' => [
        'ignore_mail' => true,
        'ignore_notifications' => true,
    ],
];
