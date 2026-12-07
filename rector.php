<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withParallel(timeoutSeconds: 360)
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/test',
    ])
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        privatization: true,
        naming: true,
    )
    ->withPhpSets(php85: true);
