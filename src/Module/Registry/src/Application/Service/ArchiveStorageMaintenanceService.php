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

use function array_diff_key;
use function array_fill_keys;
use function array_keys;
use function array_push;
use function array_values;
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

    /** Files per job step: a step has to stay far below the 30 minutes after which the worker gives a job up. */
    private const int CLEANUP_BATCH = 500;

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
     *
     * @return null|StorageMaintenance the state after the step, null when it is no longer the cleanup of this run
     */
    public function cleanup(string $runId, callable $onDeleteFailure): ?StorageMaintenance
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
                [$missing, $orphans, $needed] = $this->recheck($organizationId, $packageName, $storageKeys);
                array_push($deleted, ...$missing);
                array_push($kept, ...$needed);

                foreach ($orphans as $storageKey) {
                    try {
                        $this->packageArchiveStorage->delete($storageKey);
                        $deleted[] = $storageKey;
                    } catch (Throwable $throwable) {
                        $failed[] = $storageKey;
                        $onDeleteFailure($storageKey, $throwable);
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
        $package           = null;
        $files             = [];

        foreach ($this->packageArchiveStorage->list($this->packageArchiveKeyGenerator->organizationsPrefix()) as $file) {
            $owner = $this->packageArchiveKeyGenerator->parse($file->key);
            if (null === $owner) {
                ++$unrecognizedCount;

                continue;
            }

            // Files of one package follow each other; if they do not, its versions are only loaded again.
            if ($owner !== $package) {
                $orphans += $this->orphanRows($package, $files, $now);
                $package = $owner;
                $files   = [];
            }

            $files[] = $file;
        }

        $orphans += $this->orphanRows($package, $files, $now);

        return [array_values($orphans), $unrecognizedCount];
    }

    /**
     * @param null|array{organizationId: string, packageName: string} $package
     * @param list<ArchiveObject>                                     $files
     *
     * @return array<string, array{storage_key: string, organization_id: string, package_name: string, size: int}>
     */
    private function orphanRows(?array $package, array $files, Chronos $now): array
    {
        if (null === $package) {
            return [];
        }

        $rows = [];
        foreach ($this->findOrphans($package['organizationId'], $package['packageName'], $files, $now) as $file) {
            $rows[$file->key] = [
                'storage_key'     => $file->key,
                'organization_id' => $package['organizationId'],
                'package_name'    => $package['packageName'],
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
     * A file that is gone counts as deleted with its listed size: a step repeated after a crash
     * cannot tell it from a file that the first attempt has deleted.
     *
     * @param list<string> $storageKeys listed files of this package
     *
     * @return array{list<string>, list<string>, list<string>} missing files, files to delete, files to keep
     */
    private function recheck(string $organizationId, string $packageName, array $storageKeys): array
    {
        $listed = array_fill_keys($storageKeys, true);
        $files  = [];
        foreach ($this->packageArchiveStorage->list($this->packageArchiveKeyGenerator->packageDistPrefix($organizationId, $packageName)) as $file) {
            if (isset($listed[$file->key])) {
                $files[$file->key] = $file;
            }
        }

        $orphans = [];
        foreach ($this->findOrphans($organizationId, $packageName, array_values($files), Chronos::now('UTC')) as $file) {
            $orphans[$file->key] = $file;
        }

        return [
            array_keys(array_diff_key($listed, $files)),
            array_keys($orphans),
            array_keys(array_diff_key($files, $orphans)),
        ];
    }

    /**
     * The only rule that makes a file deletable. The files have to be listed before the call:
     * versions read earlier could miss one created in between.
     *
     * @param list<ArchiveObject> $files files of this package
     *
     * @return list<ArchiveObject>
     */
    private function findOrphans(string $organizationId, string $packageName, array $files, Chronos $now): array
    {
        $livePaths = [];
        foreach ($this->releaseStorageMetadataPort->archiveReferencesForPackage($organizationId, $packageName) as $version) {
            if (null !== $version['storage_key']) {
                $livePaths[$version['storage_key']] = true;
            }

            // Without a reference there is no computed path.
            if ('' !== trim($version['reference'])) {
                $livePaths[$this->packageArchiveKeyGenerator->key(
                    $organizationId,
                    $packageName,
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
