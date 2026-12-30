<?php

declare(strict_types=1);

namespace Packio\Registry\Application\Service;

use Cake\Chronos\Chronos;
use Packio\Registry\Api\Dto\ArchiveStorageCleanupStart;
use Packio\Registry\Application\Port\JobSchedulerPort;
use Packio\Registry\Application\Port\OrganizationStatusPort;
use Packio\Registry\Application\Port\ReleaseStorageMetadataPort;
use Packio\Registry\Application\Storage\ArchiveObject;
use Packio\Registry\Application\Storage\PackageArchiveKeyGenerator;
use Packio\Registry\Application\Storage\PackageArchiveStorageInterface;
use Packio\Registry\Domain\Entity\StorageMaintenance;
use Packio\Registry\Domain\Repository\StorageMaintenanceRepositoryInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

use function array_chunk;
use function array_diff;
use function array_fill_keys;
use function array_keys;
use function array_push;
use function array_values;
use function count;
use function in_array;
use function trim;

/**
 * Finds archive files that no package version uses and deletes them after a confirmation.
 */
final readonly class ArchiveStorageMaintenanceService
{
    public const string CHECK_JOB_TYPE   = 'storage.archives.check';
    public const string CLEANUP_JOB_TYPE = 'storage.archives.cleanup';

    private const string SYSTEM_SCOPE = 'system:storage';

    /** Both the least age of an orphan and the longest life of a report. */
    private const int THRESHOLD_HOURS = 24;

    /** Packages whose versions are read by one query: reading them one by one scans the organization each time. */
    private const int PACKAGES_PER_READ = 200;

    /** Files per job step: a step has to stay far below the 30 minutes after which the worker gives a job up. */
    private const int CLEANUP_BATCH = 500;

    /** Files deleted by one reading of the versions: a version that appears meanwhile must not lose its file. */
    private const int RECHECK_CHUNK = 20;

    public function __construct(
        private StorageMaintenanceRepositoryInterface $storageMaintenanceRepository,
        private PackageArchiveStorageInterface $packageArchiveStorage,
        private PackageArchiveKeyGenerator $packageArchiveKeyGenerator,
        private ReleaseStorageMetadataPort $releaseStorageMetadataPort,
        private OrganizationStatusPort $organizationStatusPort,
        private JobSchedulerPort $jobSchedulerPort,
    ) {}

    /**
     * @return null|string the run id, null when another operation is running
     */
    public function startCheck(): ?string
    {
        $state = $this->storageMaintenanceRepository->current();
        if ($state instanceof StorageMaintenance && $this->isRunning($state)) {
            return null;
        }

        $runId   = Uuid::uuid7()->toString();
        $started = $this->storageMaintenanceRepository->startCheck(
            $state,
            $runId,
            // A failed check is started again by the administrator, not by the queue.
            fn (): string => $this->jobSchedulerPort->enqueue(self::SYSTEM_SCOPE, self::CHECK_JOB_TYPE, [
                'run_id' => $runId,
            ], 1),
        );

        return $started ? $runId : null;
    }

    /**
     * shortcut: the whole storage is checked in one job, which the worker treats as stuck after 30 minutes;
     * split the listing into deferred steps when a storage takes longer than that.
     *
     * @return bool false when the state has moved on and nothing was done
     */
    public function check(string $runId): bool
    {
        $state = $this->storageMaintenanceRepository->current();
        if (
            ! $state instanceof StorageMaintenance
            || $state->runId() !== $runId
            || StorageMaintenance::STATUS_CHECKING !== $state->status()
        ) {
            return false;
        }

        try {
            [$orphans, $unrecognizedCount] = $this->scan();

            return $this->storageMaintenanceRepository->completeCheck($runId, $orphans, $unrecognizedCount);
        } catch (Throwable $throwable) {
            try {
                $this->storageMaintenanceRepository->failCheck($runId);
            } finally {
                // If failCheck() throws too, PHP attaches its error to this one as the previous.
                throw $throwable;
            }
        }
    }

    /** Starts deleting the orphans of the report that the administrator has confirmed. */
    public function startCleanup(string $runId): ArchiveStorageCleanupStart
    {
        $state = $this->storageMaintenanceRepository->current();
        if ($state instanceof StorageMaintenance && $this->isRunning($state)) {
            return ArchiveStorageCleanupStart::AlreadyRunning;
        }

        if (
            ! $state instanceof StorageMaintenance
            || $state->runId() !== $runId
            || StorageMaintenance::STATUS_READY !== $state->status()
            || 0 === $state->foundCount()
            || $this->isExpired($state)
        ) {
            return ArchiveStorageCleanupStart::CheckRequired;
        }

        $started = $this->storageMaintenanceRepository->startCleanup(
            $runId,
            fn (): string => $this->jobSchedulerPort->enqueue(self::SYSTEM_SCOPE, self::CLEANUP_JOB_TYPE, [
                'run_id' => $runId,
            ]),
        );

        // The state was ready a moment ago, so another operation has just taken it.
        return $started ? ArchiveStorageCleanupStart::Started : ArchiveStorageCleanupStart::AlreadyRunning;
    }

    /**
     * Deletes the next files of the list. An error of the listing or of the database leaves the whole
     * step in the list. Repeating a step, even at the same time, is safe: every file is checked again
     * and only the rows really removed from the list are counted.
     *
     * @param callable(string, Throwable): void $onDeleteFailure receives the path that could not be deleted
     * @param callable(int): void               $onMissing       receives the number of files that were already gone
     *
     * @return null|StorageMaintenance the state after the step, null when it is no longer the cleanup of this run
     */
    public function cleanup(string $runId, callable $onDeleteFailure, callable $onMissing): ?StorageMaintenance
    {
        $state = $this->stateOfCleanup($runId);
        if (! $state instanceof StorageMaintenance || StorageMaintenance::STATUS_CLEANED === $state->status()) {
            return $state;
        }

        $packages = [];
        foreach ($this->storageMaintenanceRepository->orphans($runId, self::CLEANUP_BATCH) as $orphan) {
            $packages[$orphan['organization_id']][$orphan['package_name']][] = $orphan['storage_key'];
        }

        $deleted = [];
        $kept    = [];
        $failed  = [];
        foreach ($packages as $organizationId => $organizationPackages) {
            foreach ($organizationPackages as $packageName => $storageKeys) {
                $files   = $this->storedFiles($organizationId, $packageName, $storageKeys);
                $missing = array_values(array_diff($storageKeys, array_keys($files)));
                if ([] !== $missing) {
                    // Counted as deleted: a step repeated after a crash cannot tell such a file
                    // from one that the first attempt has deleted.
                    array_push($deleted, ...$missing);
                    $onMissing(count($missing));
                }

                foreach (array_chunk($files, self::RECHECK_CHUNK) as $chunk) {
                    $orphans = $this->findOrphans($organizationId, [$packageName], $chunk, Chronos::now('UTC'));
                    foreach ($chunk as $file) {
                        if (! in_array($file, $orphans, true)) {
                            $kept[] = $file->key;

                            continue;
                        }

                        try {
                            $this->packageArchiveStorage->delete($file->key);
                            $deleted[] = $file->key;
                        } catch (Throwable $throwable) {
                            $failed[] = $file->key;
                            $onDeleteFailure($file->key, $throwable);
                        }
                    }
                }
            }
        }

        if (! $this->storageMaintenanceRepository->settleCleanup($runId, $deleted, $kept, $failed)) {
            return null;
        }

        // Refused while files are left in the list.
        $this->storageMaintenanceRepository->completeCleanup($runId);

        return $this->stateOfCleanup($runId);
    }

    /** False for a check or a cleanup that was interrupted: its job is gone. */
    public function isRunning(StorageMaintenance $storageMaintenance): bool
    {
        $jobId = $storageMaintenance->jobId();

        return null !== $jobId
            && in_array($storageMaintenance->status(), [StorageMaintenance::STATUS_CHECKING, StorageMaintenance::STATUS_CLEANING], true)
            && $this->jobSchedulerPort->isActive($jobId);
    }

    /** The storage has changed too much since the check to delete by its result. */
    public function isExpired(StorageMaintenance $storageMaintenance): bool
    {
        return $storageMaintenance->checkedAt()?->lessThan(Chronos::now('UTC')->subHours(self::THRESHOLD_HOURS)) ?? true;
    }

    /**
     * @return array{list<array{storage_key: string, organization_id: string, package_name: string, size: int}>, int}
     */
    private function scan(): array
    {
        $now               = Chronos::now('UTC');
        $orphans           = [];
        $unrecognizedCount = 0;
        $organizationId    = '';
        $files             = [];
        $packageNames      = [];

        foreach ($this->packageArchiveStorage->list($this->packageArchiveKeyGenerator->organizationsPrefix()) as $file) {
            $owner = $this->packageArchiveKeyGenerator->parse($file->key);
            if (null === $owner) {
                ++$unrecognizedCount;

                continue;
            }

            // A package whose files do not follow each other may span two groups: its versions are only read again.
            $isGroupFull = ! isset($packageNames[$owner['packageName']]) && self::PACKAGES_PER_READ === count($packageNames);
            if ($owner['organizationId'] !== $organizationId || $isGroupFull) {
                $orphans += $this->orphanRows($organizationId, $packageNames, $files, $now);
                $organizationId = $owner['organizationId'];
                $files          = [];
                $packageNames   = [];
            }

            $files[]                             = $file;
            $packageNames[$owner['packageName']] = true;
        }

        $orphans += $this->orphanRows($organizationId, $packageNames, $files, $now);

        return [array_values($orphans), $unrecognizedCount];
    }

    /**
     * @param array<string, true> $packageNames
     * @param list<ArchiveObject> $files
     *
     * @return array<string, array{storage_key: string, organization_id: string, package_name: string, size: int}>
     */
    private function orphanRows(string $organizationId, array $packageNames, array $files, Chronos $now): array
    {
        if ([] === $files) {
            return [];
        }

        $rows = [];
        foreach ($this->findOrphans($organizationId, array_keys($packageNames), $files, $now) as $file) {
            $rows[$file->key] = [
                'storage_key'     => $file->key,
                'organization_id' => $organizationId,
                'package_name'    => $this->packageArchiveKeyGenerator->parse($file->key)['packageName'] ?? '',
                'size'            => $file->size ?? 0,
            ];
        }

        return $rows;
    }

    /** Null unless the state belongs to the cleanup of this run, running or completed. */
    private function stateOfCleanup(string $runId): ?StorageMaintenance
    {
        $state = $this->storageMaintenanceRepository->current();

        return $state instanceof StorageMaintenance
            && $state->runId() === $runId
            && in_array($state->status(), [StorageMaintenance::STATUS_CLEANING, StorageMaintenance::STATUS_CLEANED], true)
                ? $state
                : null;
    }

    /**
     * @param list<string> $storageKeys listed files of this package
     *
     * @return array<string, ArchiveObject> those that are still in the storage, by path
     */
    private function storedFiles(string $organizationId, string $packageName, array $storageKeys): array
    {
        $listed = array_fill_keys($storageKeys, true);
        $files  = [];
        foreach ($this->packageArchiveStorage->list($this->packageArchiveKeyGenerator->packageDistPrefix($organizationId, $packageName)) as $file) {
            if (isset($listed[$file->key])) {
                $files[$file->key] = $file;
            }
        }

        return $files;
    }

    /**
     * The only rule that makes a file deletable. The files have to be listed before the call:
     * versions read earlier could miss one created in between.
     *
     * @param list<string>        $packageNames
     * @param list<ArchiveObject> $files        files of these packages
     *
     * @return list<ArchiveObject>
     */
    private function findOrphans(string $organizationId, array $packageNames, array $files, Chronos $now): array
    {
        $livePaths = [];
        foreach ($this->releaseStorageMetadataPort->archiveReferencesForPackages($organizationId, $packageNames) as $version) {
            if (null !== $version['storage_key']) {
                $livePaths[$version['storage_key']] = true;
            }

            // Without a reference there is no computed path. Any other error of key() has to fail the caller:
            // a skipped version would leave its file unprotected.
            if ('' !== trim($version['reference'])) {
                $livePaths[$this->packageArchiveKeyGenerator->key(
                    $organizationId,
                    $version['package_name'],
                    $version['version'],
                    $version['reference'],
                )] = true;
            }
        }

        // Asked after the versions: a deletion that has already removed them is then visible.
        if ($this->organizationStatusPort->isDeleting($organizationId)) {
            return [];
        }

        $newestAllowed = $now->subHours(self::THRESHOLD_HOURS);
        $orphans       = [];
        foreach ($files as $file) {
            if (! isset($livePaths[$file->key]) && true === $file->lastModified?->lessThanOrEquals($newestAllowed)) {
                $orphans[] = $file;
            }
        }

        return $orphans;
    }
}
