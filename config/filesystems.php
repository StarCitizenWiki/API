<?php

return [

    'default' => env('FILESYSTEM_DISK', 'local'),

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

        'comm_links' => [
            'driver' => 'local',
            'root' => storage_path('app/comm_links'),
        ],

        'comm_link_images' => [
            'driver' => 'local',
            'root' => storage_path('app/public/comm_link_images'),
        ],

        'api' => [
            'driver' => 'local',
            'root' => storage_path('app/api'),
        ],

        'starmap' => [
            'driver' => 'local',
            'root' => storage_path('app/api/starmap'),
        ],

        'vehicles' => [
            'driver' => 'local',
            'root' => storage_path('app/api/vehicles'),
        ],

        'scunpacked' => [
            'driver' => 'local',
            'root' => env('SCUNPACKED_PATH', storage_path('app/api/scunpacked-data')),
            'throw' => false,
        ],

        'scunpacked_ptu' => [
            'driver' => 'local',
            'root' => env('SCUNPACKED_PTU_PATH', storage_path('app/api/scunpacked-data-ptu')),
            'throw' => false,
        ],

        'stats' => [
            'driver' => 'local',
            'root' => storage_path('app/api/stats'),
        ],
    ],

    'links' => [
        public_path('storage') => storage_path('app/public'),
        public_path('sitemaps') => storage_path('app/sitemaps'),
    ],

];
