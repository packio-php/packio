<?php

declare(strict_types=1);

namespace Packio\Registry\Infrastructure\Persistence\Cycle\Schema;

use Cycle\Schema\Definition\Entity;
use Cycle\Schema\Definition\Field;
use Cycle\Schema\GeneratorInterface;
use Cycle\Schema\Registry;
use Packio\Registry\Domain\Entity\StorageOrphan;

final class StorageOrphanEntitySchema implements GeneratorInterface
{
    public function run(Registry $registry): Registry
    {
        if ($registry->hasEntity(StorageOrphan::class)) {
            return $registry;
        }

        $entity = new Entity()
            ->setRole('storage_orphan')
            ->setClass(StorageOrphan::class)
        ;

        // An S3 key has up to 1024 bytes; a longer value than the column would fail the whole check.
        $entity
            ->getFields()
            ->set('storageKey', new Field()->setType('string(1024)')->setColumn('storage_key')->setPrimary(true))
            ->set('runId', new Field()->setType('uuid')->setColumn('run_id'))
            ->set('organizationId', new Field()->setType('string')->setColumn('organization_id'))
            ->set('packageName', new Field()->setType('string(1024)')->setColumn('package_name'))
            ->set('size', new Field()->setType('bigInteger')->setColumn('size')->setTypecast('int'))
        ;

        $registry->register($entity);
        $registry->linkTable($entity, 'default', 'storage_orphans');
        $registry
            ->getTableSchema($entity)
            ->index(['organization_id', 'package_name'])
            ->setName('storage_orphans_package_idx')
        ;

        return $registry;
    }
}
