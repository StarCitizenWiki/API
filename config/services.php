<?php

declare(strict_types=1);

return [

    'rsi_url' => env('RSI_URL', 'https://robertsspaceindustries.com'),

    'rsi_user_agent' => env('RSI_USER_AGENT', 'starcitizen-wiki-api/1.0 (+https://api.starcitizen.wiki)'),

    'deepl' => [
        'auth_key' => env('DEEPL_AUTH_KEY'),
        'target_locale' => env('DEEPL_TARGET_LOCALE', 'de'),
        'translation_locale' => env(
            'DEEPL_TRANSLATION_LOCALE',
            strtolower(substr((string) env('DEEPL_TARGET_LOCALE', 'de'), 0, 2)) ?: 'de',
        ),
    ],

    'cloudflare' => [
        'zone_id' => env('CLOUDFLARE_ZONE_ID'),
        'api_token' => env('CLOUDFLARE_API_TOKEN'),
    ],

    'comm_links' => [
        'auto_translate_after_import' => (bool) env('COMM_LINKS_AUTO_TRANSLATE_AFTER_IMPORT', false),
    ],

    'plausible' => [
        'enabled' => env('PLAUSIBLE_ENABLED', false),
        'domain' => env('PLAUSIBLE_DOMAIN'),
        'tracking_script' => env('PLAUSIBLE_TRACKING_SCRIPT'),
    ],
];
