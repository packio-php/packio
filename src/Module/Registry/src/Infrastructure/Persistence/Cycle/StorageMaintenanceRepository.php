<?php

declare(strict_types=1);

namespace Packio\Registry\Infrastructure\Persistence\Cycle;

use Cake\Chronos\Chronos;
use Common\Persistence\Cycle\HasDatabaseAccessTrait;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\Injection\Expression;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Query\OnConflict;
use Packio\Registry\Domain\Entity\StorageMaintenance;
use Packio\Registry\Domain\Repository\StorageMaintenanceRepositoryInterface;
use Sirix\Cycle\Extension\Repository\AbstractWriteRepository;

use function array_chunk;
use function array_column;
use function array_map;
use function array_sum;
use function count;

/**
 * @extends AbstractWriteRepository<StorageMaintenance>
 */
final class StorageMaintenanceRepository extends AbstractWriteRepository implements StorageMaintenanceRepositoryInterface
{
    use HasDatabaseAccessTrait;

    private const string ENTITY_CLASS  = StorageMaintenance::class;
    private const string STATE_TABLE   = 'storage_maintenance';
    private const string ORPHANS_TABLE = 'storage_orphans';

    /** Five parameters per row; PostgreSQL allows 65535 per statement. */
    private const int INSERT_CHUNK = 1000;

    public function current(): ?StorageMaintenance
    {
        $entity = $this->select()->where('scope', StorageMaintenance::SCOPE_ARCHIVES)->fetchOne();
        if (! $entity instanceof StorageMaintenance) {
            return null;
        }

        // The state is written past the ORM: a copy left in the heap would hide later changes.
        $this->orm->getHeap()->detach($entity);

        return $entity;
    }

    public function startCheck(?StorageMaintenance $previous, string $runId, callable $enqueue): bool
    {
        return $this->database()->transaction(function(DatabaseInterface $database) use ($previous, $runId, $enqueue): bool {
            $values = [
                'run_id'             => $runId,
                'status'             => StorageMaintenance::STATUS_CHECKING,
                'job_id'             => null,
                'checked_at'         => null,
                'cleaned_at'         => null,
                'found_count'        => 0,
                'found_bytes'        => 0,
                'unrecognized_count' => 0,
                'deleted_count'      => 0,
                'deleted_bytes'      => 0,
                'kept_count'         => 0,
                'failed_count'       => 0,
            ];

            // A cleanup keeps the run id of its check, so the status has to match as well.
            $started = $previous instanceof StorageMaintenance
                ? $this->transition($database, $previous->runId(), $previous->status(), $values)
                : $this->insertState($database, $values);

            return $started && $this->attachJob($database, $runId, StorageMaintenance::STATUS_CHECKING, $enqueue);
        });
    }

    public function completeCheck(string $runId, array $orphans, int $unrecognizedCount): bool
    {
        return $this->database()->transaction(function(DatabaseInterface $database) use ($runId, $orphans, $unrecognizedCount): bool {
            $completed = $this->transition($database, $runId, StorageMaintenance::STATUS_CHECKING, [
                'status'             => StorageMaintenance::STATUS_READY,
                'checked_at'         => Chronos::now('UTC'),
                'found_count'        => count($orphans),
                'found_bytes'        => array_sum(array_column($orphans, 'size')),
                'unrecognized_count' => $unrecognizedCount,
            ]);
            if (! $completed) {
                return false;
            }

            $database->delete(self::ORPHANS_TABLE)->run();
            foreach (array_chunk($orphans, self::INSERT_CHUNK) as $chunk) {
                $database
                    ->insert(self::ORPHANS_TABLE)
                    ->columns(['storage_key', 'run_id', 'organization_id', 'package_name', 'size'])
                    ->values(array_map(
                        static fn (array $orphan): array => [
                            $orphan['storage_key'],
                            $runId,
                            $orphan['organization_id'],
                            $orphan['package_name'],
                            $orphan['size'],
                        ],
                        $chunk,
                    ))
                    ->run()
                ;
            }

            return true;
        });
    }

    public function failCheck(string $runId): bool
    {
        return $this->database()->transaction(function(DatabaseInterface $database) use ($runId): bool {
            $failed = $this->transition($database, $runId, StorageMaintenance::STATUS_CHECKING, [
                'status' => StorageMaintenance::STATUS_FAILED,
            ]);
            if ($failed) {
                $database->delete(self::ORPHANS_TABLE)->run();
            }

            return $failed;
        });
    }

    public function startCleanup(string $runId, callable $enqueue): bool
    {
        return $this->database()->transaction(
            fn (DatabaseInterface $database): bool => $this->transition($database, $runId, StorageMaintenance::STATUS_READY, [
                'status' => StorageMaintenance::STATUS_CLEANING,
                'job_id' => null,
            ]) && $this->attachJob($database, $runId, StorageMaintenance::STATUS_CLEANING, $enqueue),
        );
    }

    public function orphans(string $runId, int $limit): array
    {
        $rows = $this->database()
            ->select(['storage_key', 'organization_id', 'package_name', 'size'])
            ->from(self::ORPHANS_TABLE)
            ->where('run_id', $runId)
            ->orderBy([
                'organization_id' => 'ASC',
                'package_name'    => 'ASC',
                'storage_key'     => 'ASC',
            ])
            ->limit($limit)
            ->fetchAll()
        ;

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'storage_key'     => (string) $row['storage_key'],
                'organization_id' => (string) $row['organization_id'],
                'package_name'    => (string) $row['package_name'],
                'size'            => (int) $row['size'],
            ];
        }

        return $result;
    }

    public function settleCleanup(string $runId, array $deletedKeys, array $keptKeys, array $failedKeys): bool
    {
        return $this->database()->transaction(function(DatabaseInterface $database) use ($runId, $deletedKeys, $keptKeys, $failedKeys): bool {
            // Locks the state first: the same batch settled twice at once must be counted once.
            $locked = $this->transition($database, $runId, StorageMaintenance::STATUS_CLEANING, [
                'status' => StorageMaintenance::STATUS_CLEANING,
            ]);
            if (! $locked) {
                return false;
            }

            $deleted = $this->removeOrphans($database, $runId, $deletedKeys);
            $kept    = $this->removeOrphans($database, $runId, $keptKeys);
            $failed  = $this->removeOrphans($database, $runId, $failedKeys);

            return $this->transition($database, $runId, StorageMaintenance::STATUS_CLEANING, [
                'deleted_count' => new Expression('deleted_count + ?', $deleted['count']),
                'deleted_bytes' => new Expression('deleted_bytes + ?', $deleted['bytes']),
                'kept_count'    => new Expression('kept_count + ?', $kept['count']),
                'failed_count'  => new Expression('failed_count + ?', $failed['count']),
            ]);
        });
    }

    public function completeCleanup(string $runId): bool
    {
        // The list of a run only shrinks during its cleanup, so an empty one stays empty.
        return 0 === $this->countOrphans($runId) && $this->transition($this->database(), $runId, StorageMaintenance::STATUS_CLEANING, [
            'status'     => StorageMaintenance::STATUS_CLEANED,
            'cleaned_at' => Chronos::now('UTC'),
        ]);
    }

    public function countOrphans(string $runId): int
    {
        return $this->database()->select()->from(self::ORPHANS_TABLE)->where('run_id', $runId)->count();
    }

    public function countOrganizations(string $runId): int
    {
        return (int) $this->database()
            ->select([new Fragment('COUNT(DISTINCT organization_id)')])
            ->from(self::ORPHANS_TABLE)
            ->where('run_id', $runId)
            ->run()
            ->fetchColumn()
        ;
    }

    public function organizationTotals(string $runId, int $limit, int $offset = 0): array
    {
        $rows = $this->database()
            ->select(['organization_id', new Fragment('COUNT(*) AS files'), new Fragment('SUM(size) AS bytes')])
            ->from(self::ORPHANS_TABLE)
            ->where('run_id', $runId)
            ->groupBy('organization_id')
            ->orderBy([
                'bytes'           => 'DESC',
                'organization_id' => 'ASC',
            ])
            ->limit($limit)
            ->offset($offset)
            ->fetchAll()
        ;

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'organization_id' => (string) $row['organization_id'],
                'count'           => (int) $row['files'],
                'bytes'           => (int) $row['bytes'],
            ];
        }

        return $result;
    }

    public function packageTotals(string $runId, array $organizationIds): array
    {
        if ([] === $organizationIds) {
            return [];
        }

        $rows = $this->database()
            ->select(['organization_id', 'package_name', new Fragment('COUNT(*) AS files'), new Fragment('SUM(size) AS bytes')])
            ->from(self::ORPHANS_TABLE)
            ->where('run_id', $runId)
            ->where('organization_id', 'in', $organizationIds)
            ->groupBy('organization_id')
            ->groupBy('package_name')
            ->orderBy([
                'bytes'           => 'DESC',
                'organization_id' => 'ASC',
                'package_name'    => 'ASC',
            ])
            ->fetchAll()
        ;

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'organization_id' => (string) $row['organization_id'],
                'package_name'    => (string) $row['package_name'],
                'count'           => (int) $row['files'],
                'bytes'           => (int) $row['bytes'],
            ];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function transition(DatabaseInterface $database, string $runId, string $status, array $values): bool
    {
        return 1 === $database
            ->update(self::STATE_TABLE, $values)
            ->where('scope', StorageMaintenance::SCOPE_ARCHIVES)
            ->where('run_id', $runId)
            ->where('status', $status)
            ->run()
        ;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function insertState(DatabaseInterface $database, array $values): bool
    {
        // Returns the primary key of the inserted row, nothing on conflict.
        return StorageMaintenance::SCOPE_ARCHIVES === $database
            ->insert(self::STATE_TABLE)
            ->values([
                'scope' => StorageMaintenance::SCOPE_ARCHIVES,
                ...$values,
            ])
            ->onConflict(OnConflict::target('scope')->doNothing())
            ->run()
        ;
    }

    /**
     * @param callable(): string $enqueue
     */
    private function attachJob(DatabaseInterface $database, string $runId, string $status, callable $enqueue): bool
    {
        return $this->transition($database, $runId, $status, [
            'job_id' => $enqueue(),
        ]);
    }

    /**
     * @param list<string> $storageKeys
     *
     * @return array{count: int, bytes: int}
     */
    private function removeOrphans(DatabaseInterface $database, string $runId, array $storageKeys): array
    {
        if ([] === $storageKeys) {
            return [
                'count' => 0,
                'bytes' => 0,
            ];
        }

        $sizes = $database
            ->select(['size'])
            ->from(self::ORPHANS_TABLE)
            ->where('run_id', $runId)
            ->where('storage_key', 'in', $storageKeys)
            ->fetchAll()
        ;
        $database
            ->delete(self::ORPHANS_TABLE)
            ->where('run_id', $runId)
            ->where('storage_key', 'in', $storageKeys)
            ->run()
        ;

        return [
            'count' => count($sizes),
            'bytes' => (int) array_sum(array_column($sizes, 'size')),
        ];
    }
}
