<?php

declare(strict_types=1);

use Sirix\Config\EnvType;

return [
    'resource_limits' => [
        'webhook_bytes'       => \env('WEBHOOK_MAX_BYTES', 1_048_576, EnvType::Int),
        'request_bytes'       => \env('REQUEST_MAX_BYTES', 33_554_432, EnvType::Int),
        'upstream_bytes'      => \env('UPSTREAM_MAX_BYTES', 16_777_216, EnvType::Int),
        'git_memory_bytes'    => \env('GIT_MEMORY_MAX_BYTES', 536_870_912, EnvType::Int),
        'git_seconds'         => \env('GIT_TIMEOUT_SECONDS', 120, EnvType::Int),
        'git_workspace_bytes' => \env('GIT_WORKSPACE_MAX_BYTES', 1_073_741_824, EnvType::Int),
    ],
];
