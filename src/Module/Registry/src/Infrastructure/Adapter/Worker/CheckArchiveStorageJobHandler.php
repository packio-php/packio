<?php

declare(strict_types=1);

namespace Packio\Registry\Infrastructure\Adapter\Worker;

use Packio\Registry\Application\Service\ArchiveStorageMaintenanceService;
use Packio\Worker\Api\Job\JobHandlerInterface;
use Packio\Worker\Api\Job\JobLoggerInterface;
use Packio\Worker\Api\Job\JobResult;
use Throwable;

use function is_string;

final readonly class CheckArchiveStorageJobHandler implements JobHandlerInterface
{
    public const string TYPE = ArchiveStorageMaintenanceService::CHECK_JOB_TYPE;

    public function __construct(private ArchiveStorageMaintenanceService $archiveStorageMaintenanceService) {}

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, JobLoggerInterface $jobLogger): JobResult
    {
        $runId = $payload['run_id'] ?? null;
        if (! is_string($runId) || '' === $runId) {
            return JobResult::failure('Run ID is required.', shouldRetry: false);
        }

        try {
            $checked = $this->archiveStorageMaintenanceService->check($runId);
        } catch (Throwable $throwable) {
            $jobLogger->error('Archive storage check failed.', [
                'run_id' => $runId,
                'error'  => $throwable->getMessage(),
            ]);

            return JobResult::failure($throwable->getMessage(), shouldRetry: false);
        }

        return JobResult::success([
            'outcome' => $checked ? 'checked' : 'skipped',
        ]);
    }
}
