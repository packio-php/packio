<?php

declare(strict_types=1);

use Sirix\Config\EnvType;

return [
    'inertia' => [
        'ssr'           => [
            'enabled'         => \env('INERTIA_SSR_ENABLED', true, EnvType::Bool),
            'url'             => \env('INERTIA_SSR_URL', 'http://127.0.0.1:13714/render', EnvType::String),
            'timeout'         => \env('INERTIA_SSR_TIMEOUT', 1.0, EnvType::Float),
            'connect_timeout' => \env('INERTIA_SSR_CONNECT_TIMEOUT', 1.0, EnvType::Float),
        ],
        'exclude_paths' => [
            '/health',
            '/webhooks/*',
            '/packages.json',
            '/private/packages.json',
            '/p2/*',
            '/dist/*',
            '/api/*',
            '/sitemap.xml',
        ],
    ],
];
