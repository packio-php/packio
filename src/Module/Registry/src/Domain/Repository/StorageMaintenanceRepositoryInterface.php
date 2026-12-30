<?php

declare(strict_types=1);

namespace Packio\Registry\Domain\Repository;

use Packio\Registry\Domain\Entity\StorageMaintenance;

/**
 * Every write is conditional on the run and its status: false means that the state
 * has moved on and nothing was changed.
 */
interface StorageMaintenanceRepositoryInterface
{
    public function current(): ?StorageMaintenance;

    /**
     * Starts a new check if the state is still the one the caller has seen (null: no state yet).
     * The job is enqueued in the same transaction, only by the winner.
     *
     * @param callable(): string $enqueue returns the job id
     */
    public function startCheck(?StorageMaintenance $previous, string $runId, callable $enqueue): bool;

    /**
     * Replaces the previous list with the orphans of this run.
     *
     * @param list<array{storage_key: string, organization_id: string, package_name: string, size: int}> $orphans
     */
    public function completeCheck(string $runId, array $orphans, int $unrecognizedCount): bool;

    /** Drops the list, so nothing can be deleted until the next successful check. */
    public function failCheck(string $runId): bool;

    /**
     * @param callable(): string $enqueue returns the job id
     */
    public function startCleanup(string $runId, callable $enqueue): bool;

    /**
     * Files of one package follow each other.
     *
     * @return list<array{storage_key: string, organization_id: string, package_name: string, size: int}>
     */
    public function orphans(string $runId, int $limit): array;

    /**
     * Removes processed files from the list and adds them to the totals. A file that is
     * no longer listed is not counted again.
     *
     * @param list<string> $deletedKeys
     * @param list<string> $keptKeys
     * @param list<string> $failedKeys
     */
    public function settleCleanup(string $runId, array $deletedKeys, array $keptKeys, array $failedKeys): bool;

    /** Refused while files are left in the list. */
    public function completeCleanup(string $runId): bool;

    public function countOrphans(string $runId): int;

    public function countOrganizations(string $runId): int;

    /**
     * Largest organizations first.
     *
     * @return list<array{organization_id: string, count: int, bytes: int}>
     */
    public function organizationTotals(string $runId, int $limit, int $offset = 0): array;

    /**
     * Largest packages first.
     *
     * @param list<string> $organizationIds
     *
     * @return list<array{organization_id: string, package_name: string, count: int, bytes: int}>
     */
    public function packageTotals(string $runId, array $organizationIds): array;
}
