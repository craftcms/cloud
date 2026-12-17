<?php

/**
 * Craft Cloud Configuration
 *
 * Craft Cloud sets the environment variables, so projects rarely need to publish this file.
 */

declare(strict_types=1);

return [
    'environment_id' => env('CRAFT_CLOUD_ENVIRONMENT_ID'),
    'signing_key' => env('CRAFT_CLOUD_SIGNING_KEY'),

    'gateway' => [
        'url' => env('CRAFT_CLOUD_GATEWAY_URL', 'https://gateway.craft.cloud'),
    ],

    'static_cache' => [
        // How long the CDN may cache pages that set no lifetime of their own, in seconds.
        'max_age' => 31_536_000,
        'stale_while_revalidate' => 3600,
    ],
];
