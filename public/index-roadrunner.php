<?php

declare(strict_types=1);

use Mezzio\Application;
use Mezzio\MiddlewareFactory;
use Psr\Container\ContainerInterface;
use Sirix\Mezzio\RoadRunner\Http\RoadRunnerHttpEntrypoint;
use Sirix\Mezzio\RoadRunner\Http\RoadRunnerHttpTransportInterface;

ob_start(static function (string $output): string {
    if ('' !== $output) {
        fwrite(STDERR, "Unexpected PHP worker stdout was suppressed.\n");
    }

    return '';
}, 1);

\chdir(\dirname(__DIR__));

require 'vendor/autoload.php';

/** @var ContainerInterface $container */
$container = require 'config/container.php';

/** @var Application $application */
$application = $container->get(Application::class);

/** @var MiddlewareFactory $middlewareFactory */
$middlewareFactory = $container->get(MiddlewareFactory::class);

(require 'config/pipeline.php')($application, $middlewareFactory, $container);
(require 'config/routes.php')($application, $middlewareFactory, $container);

$container->get(RoadRunnerHttpEntrypoint::class)->run(
    $container->get(RoadRunnerHttpTransportInterface::class),
);
