<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

return (new Configuration())
    ->addPathToScan(__DIR__ . '/config', isDev: false)
    ->addPathsToScan([
        ...glob(__DIR__ . '/src/*/config', GLOB_ONLYDIR),
        ...glob(__DIR__ . '/src/Module/*/config', GLOB_ONLYDIR),
    ], isDev: false)
    ->addPathToScan(__DIR__ . '/bin', isDev: false)
    ->addPathToScan(__DIR__ . '/data/db/cycle/migrations', isDev: false)
    // Cycle loads migration files dynamically; they are not Composer PSR-4 classes.
    ->ignoreUnknownClassesRegex('~^Migration\\\\~')
    ->ignoreUnknownClasses([
        // Optional providers in config/config.php are guarded by class_exists().
        'Mezzio\\Swoole\\ConfigProvider',
        'Mezzio\\Tooling\\ConfigProvider',
    ])
    // Functions declared in bin/create-release-tag.php itself.
    ->ignoreUnknownFunctions(['fail', 'git', 'gitStatus', 'gitSucceeds', 'releaseVersion', 'requirePublishedMain'])
    // The PostgreSQL driver is used by Cycle's configured production DB.
    ->ignoreErrorsOnExtension('ext-pdo_pgsql', [ErrorType::UNUSED_DEPENDENCY])
    // Production sessions use it through mezzio/mezzio-session-ext.
    ->ignoreErrorsOnExtension('ext-session', [ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV])
    // Keep the existing runtime extension contract for SDK/XML/TLS consumers.
    ->ignoreErrorsOnExtension('ext-dom', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnExtension('ext-iconv', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnExtension('ext-openssl', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnExtension('ext-simplexml', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnExtension('ext-xmlwriter', [ErrorType::UNUSED_DEPENDENCY])
    // The schema migration CLI is conditionally registered by Cycle's provider.
    ->ignoreErrorsOnPackage('cycle/schema-migrations-generator', [ErrorType::UNUSED_DEPENDENCY])
    // ServiceManager lazy_services in config/autoload/dependencies.global.php.
    ->ignoreErrorsOnPackage('friendsofphp/proxy-manager-lts', [ErrorType::UNUSED_DEPENDENCY])
    // CLI entrypoint and installation plugin are invoked outside scanned PHP code.
    ->ignoreErrorsOnPackage('laminas/laminas-cli', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackage('laminas/laminas-component-installer', [ErrorType::UNUSED_DEPENDENCY])
    // Laminas CLI ContainerResolver uses ArrayUtils for application config merging.
    ->ignoreErrorsOnPackage('laminas/laminas-stdlib', [ErrorType::UNUSED_DEPENDENCY]);
