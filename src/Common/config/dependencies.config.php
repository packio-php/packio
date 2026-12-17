<?php

declare(strict_types=1);

use Common\Infrastructure\ObjectMapper\ObjectMapperRuntimeWarmer;
use Common\Persistence\Cycle\OrmRuntimeWarmer;
use Common\Provider\SourceProviderMetadataCatalog;
use Cycle\ORM\ORMInterface;
use Laminas\ServiceManager\AbstractFactory\ConfigAbstractFactory;
use Sirix\Mezzio\RoadRunner\Runtime\CycleOrmHeapResetter;
use Sirix\Mezzio\RoadRunner\Runtime\CycleOrmHeapResetterDelegator;
use Sirix\Mezzio\RoadRunner\Runtime\LoggerRuntimeResetter;
use Sirix\Mezzio\RoadRunner\Runtime\PhpSessionRuntimeResetter;
use Sirix\ObjectMapper\Contract\WarmableObjectMapperInterface;
use Yiisoft\Validator\Validator;
use Yiisoft\Validator\ValidatorInterface;

return [
    'dependencies'               => [
        'invokables' => [
            SourceProviderMetadataCatalog::class => SourceProviderMetadataCatalog::class,
        ],
        'factories'  => [
            Validator::class                 => ConfigAbstractFactory::class,
            ObjectMapperRuntimeWarmer::class => ConfigAbstractFactory::class,
            OrmRuntimeWarmer::class          => ConfigAbstractFactory::class,
        ],
        'aliases'    => [
            ValidatorInterface::class => Validator::class,
        ],
        'delegators' => [
            'orm' => [CycleOrmHeapResetterDelegator::class],
        ],
    ],
    'runtime_resetters'          => [
        CycleOrmHeapResetter::class,
        LoggerRuntimeResetter::class,
        PhpSessionRuntimeResetter::class,
    ],
    'runtime_warmers'            => [
        OrmRuntimeWarmer::class,
        ObjectMapperRuntimeWarmer::class,
    ],
    ConfigAbstractFactory::class => [
        ObjectMapperRuntimeWarmer::class => [
            WarmableObjectMapperInterface::class,
        ],
        OrmRuntimeWarmer::class          => [
            ORMInterface::class,
        ],
        Validator::class                 => [],
    ],
];
