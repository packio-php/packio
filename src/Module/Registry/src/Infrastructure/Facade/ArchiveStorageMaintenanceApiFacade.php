<?php

declare(strict_types=1);

namespace Packio\Registry\Infrastructure\Facade;

use Packio\Registry\Api\ArchiveStorageMaintenanceApiFacadeInterface;
use Packio\Registry\Api\Dto\ArchiveStorageCleanupStart;
use Packio\Registry\Api\Dto\ArchiveStorageReportDto;
use Packio\Registry\Api\Dto\ArchiveStorageStatus;
use Packio\Registry\Application\Service\ArchiveStorageMaintenanceService;
use Packio\Registry\Domain\Entity\StorageMaintenance;
use Packio\Registry\Domain\Repository\StorageMaintenanceRepositoryInterface;
use Packio\Shared\Api\Dto\PaginatedResultDto;

use function array_column;
use function ceil;
use function max;
use function min;

final readonly class ArchiveStorageMaintenanceApiFacade implements ArchiveStorageMaintenanceApiFacadeInterface
{
    public function __construct(
        private ArchiveStorageMaintenanceService $archiveStorageMaintenanceService,
        private StorageMaintenanceRepositoryInterface $storageMaintenanceRepository,
    ) {}

    public function startCheck(): ?string
    {
        return $this->archiveStorageMaintenanceService->startCheck();
    }

    public function startCleanup(string $runId): ArchiveStorageCleanupStart
    {
        return $this->archiveStorageMaintenanceService->startCleanup($runId);
    }

    public function report(int $page = 1, int $perPage = 20): ArchiveStorageReportDto
    {
        $state  = $this->storageMaintenanceRepository->current();
        $status = $this->status($state);
        if (ArchiveStorageStatus::Interrupted === $status) {
            // The job may have finished between reading the state and the job.
            $state  = $this->storageMaintenanceRepository->current();
            $status = $this->status($state);
        }

        if (! $state instanceof StorageMaintenance) {
            return new ArchiveStorageReportDto($status, new PaginatedResultDto([], 0, 1, $perPage));
        }

        return new ArchiveStorageReportDto(
            status: $status,
            organizations: $this->organizations($state->runId(), $page, $perPage),
            runId: $state->runId(),
            jobId: $state->jobId(),
            checkedAt: $state->checkedAt(),
            cleanedAt: $state->cleanedAt(),
            foundCount: $state->foundCount(),
            foundBytes: $state->foundBytes(),
            unrecognizedCount: $state->unrecognizedCount(),
            deletedCount: $state->deletedCount(),
            deletedBytes: $state->deletedBytes(),
            keptCount: $state->keptCount(),
            failedCount: $state->failedCount(),
            remainingCount: $this->storageMaintenanceRepository->countOrphans($state->runId()),
        );
    }

    private function status(?StorageMaintenance $state): ArchiveStorageStatus
    {
        if (! $state instanceof StorageMaintenance) {
            return ArchiveStorageStatus::Never;
        }

        $status = ArchiveStorageStatus::from($state->status());

        return match ($status) {
            ArchiveStorageStatus::Checking, ArchiveStorageStatus::Cleaning => $this->archiveStorageMaintenanceService->isRunning($state)
                ? $status
                : ArchiveStorageStatus::Interrupted,
            ArchiveStorageStatus::Ready                                    => $this->archiveStorageMaintenanceService->isExpired($state)
                ? ArchiveStorageStatus::Expired
                : $status,
            default                                                        => $status,
        };
    }

    /**
     * @return PaginatedResultDto<array{id: string, count: int, bytes: int, packages: list<array{name: string, count: int, bytes: int}>}>
     */
    private function organizations(string $runId, int $page, int $perPage): PaginatedResultDto
    {
        $total = $this->storageMaintenanceRepository->countOrganizations($runId);
        // The list shrinks during a cleanup, so the requested page may be gone.
        $page   = max(1, min($page, (int) ceil($total / $perPage)));
        $totals = $this->storageMaintenanceRepository->organizationTotals($runId, $perPage, ($page - 1) * $perPage);

        $packages = [];
        foreach ($this->storageMaintenanceRepository->packageTotals($runId, array_column($totals, 'organization_id')) as $package) {
            $packages[$package['organization_id']][] = [
                'name'  => $package['package_name'],
                'count' => $package['count'],
                'bytes' => $package['bytes'],
            ];
        }

        $items = [];
        foreach ($totals as $organization) {
            $items[] = [
                'id'       => $organization['organization_id'],
                'count'    => $organization['count'],
                'bytes'    => $organization['bytes'],
                'packages' => $packages[$organization['organization_id']] ?? [],
            ];
        }

        return new PaginatedResultDto($items, $total, $page, $perPage);
    }
}
