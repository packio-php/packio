<?php

declare(strict_types=1);

namespace Packio\Registry\Application\Service;

use Cake\Chronos\Chronos;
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

use function array_values;
use function in_array;
use function trim;

/**
 * Finds archive files that no package version uses.
 */
final readonly class ArchiveStorageMaintenanceService
{
    public const string CHECK_JOB_TYPE = 'storage.archives.check';

    private const string SYSTEM_SCOPE = 'system:storage';

    /** Both the least age of an orphan and the longest life of a report. */
    private const int THRESHOLD_HOURS = 24;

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
