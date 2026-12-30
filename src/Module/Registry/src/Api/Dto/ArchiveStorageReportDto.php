<?php

declare(strict_types=1);

namespace Packio\Registry\Api\Dto;

use Cake\Chronos\Chronos;
use Packio\Shared\Api\Dto\PaginatedResultDto;

final readonly class ArchiveStorageReportDto
{
    /**
     * @param int                                                                                                                        $remainingCount files still listed for deletion
     * @param PaginatedResultDto<array{id: string, count: int, bytes: int, packages: list<array{name: string, count: int, bytes: int}>}> $organizations  largest first
     */
    public function __construct(
        public ArchiveStorageStatus $status,
        public PaginatedResultDto $organizations,
        public ?string $runId = null,
        public ?string $jobId = null,
        public ?Chronos $checkedAt = null,
        public ?Chronos $cleanedAt = null,
        public int $foundCount = 0,
        public int $foundBytes = 0,
        public int $unrecognizedCount = 0,
        public int $deletedCount = 0,
        public int $deletedBytes = 0,
        public int $keptCount = 0,
        public int $failedCount = 0,
        public int $remainingCount = 0,
    ) {}
}
