<?php

declare(strict_types=1);

use Sirix\Config\EnvType;

return [
    'storage' => [
        'archive' => [
            'driver'                            => \env('PACKAGE_ARCHIVE_STORAGE_DRIVER', 'local', EnvType::String),
            'max_archive_bytes'                 => \env('PACKAGE_ARCHIVE_MAX_BYTES', 52_428_800, EnvType::Int),
            'fallback_to_source_on_unavailable' => \env('PACKAGE_ARCHIVE_FALLBACK_TO_SOURCE_ON_UNAVAILABLE', false, EnvType::Bool),
            'local'                             => [
                'path'   => \env('PACKAGE_ARCHIVE_LOCAL_PATH', 'data/package-archives', EnvType::String),
                'prefix' => \env('PACKAGE_ARCHIVE_LOCAL_PREFIX', 'private', EnvType::String),
            ],
            's3'                                => [
                'bucket'                    => \env('PACKAGE_ARCHIVE_S3_BUCKET', '', EnvType::String),
                'region'                    => \env('PACKAGE_ARCHIVE_S3_REGION', 'fsn1', EnvType::String),
                'endpoint'                  => \env('PACKAGE_ARCHIVE_S3_ENDPOINT', '', EnvType::String),
                'access_key'                => \env('PACKAGE_ARCHIVE_S3_ACCESS_KEY', '', EnvType::String),
                'secret_key'                => \env('PACKAGE_ARCHIVE_S3_SECRET_KEY', '', EnvType::String),
                'path_style_endpoint'       => \env('PACKAGE_ARCHIVE_S3_PATH_STYLE_ENDPOINT', false, EnvType::Bool),
                'use_ssl'                   => \env('PACKAGE_ARCHIVE_S3_USE_SSL', true, EnvType::Bool),
                'prefix'                    => \env('PACKAGE_ARCHIVE_S3_PREFIX', 'private', EnvType::String),
                'multipart_threshold_bytes' => \env('PACKAGE_ARCHIVE_S3_MULTIPART_THRESHOLD_BYTES', 16_777_216, EnvType::Int),
                'temporary_url_ttl_seconds' => \env('PACKAGE_ARCHIVE_S3_TEMPORARY_URL_TTL_SECONDS', 300, EnvType::Int),
            ],
        ],
    ],
];
