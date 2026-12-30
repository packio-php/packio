<?php

declare(strict_types=1);

namespace Packio\Registry\Api;

use Packio\Registry\Api\Dto\ArchiveStorageCleanupStart;
use Packio\Registry\Api\Dto\ArchiveStorageReportDto;

interface ArchiveStorageMaintenanceApiFacadeInterface
{
    /**
     * Starts a background check of the whole archive storage. A job that cannot be enqueued raises an exception.
     *
     * @return null|string the run id, null when a check or a cleanup is already running
     */
    public function startCheck(): ?string;

    /**
     * Starts the background deletion of the files found by the check with this run id.
     * A job that cannot be enqueued raises an exception.
     */
    public function startCleanup(string $runId): ArchiveStorageCleanupStart;

    /** The latest check and cleanup; a page past the end shows the last one. */
    public function report(int $page = 1, int $perPage = 20): ArchiveStorageReportDto;
}
