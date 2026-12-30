<?php

declare(strict_types=1);

namespace Packio\Registry\Infrastructure\Persistence\Cycle\Schema;

use Cycle\Schema\Definition\Entity;
use Cycle\Schema\Definition\Field;
use Cycle\Schema\GeneratorInterface;
use Cycle\Schema\Registry;
use Cycle\Schema\Table\Column;
use Packio\Registry\Domain\Entity\StorageMaintenance;
use Packio\Registry\Infrastructure\Persistence\Cycle\StorageMaintenanceRepository;
use Sirix\Cycle\Extension\Typecast\Chronos\ChronosNativeTypecast;

final class StorageMaintenanceEntitySchema implements GeneratorInterface
{
    public function run(Registry $registry): Registry
    {
        if ($registry->hasEntity(StorageMaintenance::class)) {
            return $registry;
        }

        $entity = new Entity()
            ->setRole('storage_maintenance')
            ->setClass(StorageMaintenance::class)
            /** @phpstan-ignore-next-line */
            ->setRepository(StorageMaintenanceRepository::class)
        ;

        $entity
            ->getFields()
            ->set('scope', new Field()->setType('string')->setColumn('scope')->setPrimary(true))
            ->set('runId', new Field()->setType('uuid')->setColumn('run_id'))
            ->set('status', new Field()->setType('string')->setColumn('status'))
            ->set('jobId', new Field()->setType('string')->setColumn('job_id'))
            ->set(
                'checkedAt',
                new Field()
                    ->setType('datetime')
                    ->setColumn('checked_at')
                    ->setTypecast([ChronosNativeTypecast::class, 'toChronos']),
            )
            ->set(
                'cleanedAt',
                new Field()
                    ->setType('datetime')
                    ->setColumn('cleaned_at')
                    ->setTypecast([ChronosNativeTypecast::class, 'toChronos']),
            )
            ->set('foundCount', new Field()->setType('integer')->setColumn('found_count')->setTypecast('int'))
            ->set('foundBytes', new Field()->setType('bigInteger')->setColumn('found_bytes')->setTypecast('int'))
            ->set('unrecognizedCount', new Field()->setType('integer')->setColumn('unrecognized_count')->setTypecast('int'))
            ->set('deletedCount', new Field()->setType('integer')->setColumn('deleted_count')->setTypecast('int'))
            ->set('deletedBytes', new Field()->setType('bigInteger')->setColumn('deleted_bytes')->setTypecast('int'))
            ->set('keptCount', new Field()->setType('integer')->setColumn('kept_count')->setTypecast('int'))
            ->set('failedCount', new Field()->setType('integer')->setColumn('failed_count')->setTypecast('int'))
        ;

        foreach (['jobId', 'checkedAt', 'cleanedAt'] as $nullableField) {
            $entity->getFields()->get($nullableField)->getOptions()->set(Column::OPT_NULLABLE, true);
        }

        $registry->register($entity);
        $registry->linkTable($entity, 'default', 'storage_maintenance');

        return $registry;
    }
}
