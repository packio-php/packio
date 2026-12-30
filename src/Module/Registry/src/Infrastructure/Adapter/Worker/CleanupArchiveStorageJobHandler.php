<?php

declare(strict_types=1);

namespace Packio\Registry\Infrastructure\Adapter\Worker;

use Packio\Audit\Api\AuditApiFacadeInterface;
use Packio\Registry\Application\Service\ArchiveStorageMaintenanceService;
use Packio\Registry\Domain\Entity\StorageMaintenance;
use Packio\Worker\Api\Job\JobHandlerInterface;
use Packio\Worker\Api\Job\JobLoggerInterface;
use Packio\Worker\Api\Job\JobResult;
use Throwable;

use function is_string;

final readonly class CleanupArchiveStorageJobHandler implements JobHandlerInterface
{
    public const string TYPE = ArchiveStorageMaintenanceService::CLEANUP_JOB_TYPE;

    private const string COMPLETED_EVENT = 'storage.cleanup.completed';

    public function __construct(
        private ArchiveStorageMaintenanceService $archiveStorageMaintenanceService,
        private AuditApiFacadeInterface $auditApiFacade,
    ) {}

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, JobLoggerInterface $jobLogger): JobResult
    {
        $runId = $payload['run_id'] ?? null;
        if (! is_string($runId) || '' === $runId) {
            return JobResult::failure('Run ID is required.', shouldRetry: false);
        }

        $failed     = 0;
        $firstPath  = '';
        $firstError = '';
        $missing    = 0;

        try {
            try {
                $state = $this->archiveStorageMaintenanceService->cleanup(
                    $runId,
                    static function(string $storageKey, Throwable $throwable) use (&$failed, &$firstPath, &$firstError): void {
                        if (0 === $failed++) {
                            $firstPath  = $storageKey;
                            $firstError = $throwable->getMessage();
                        }
                    },
                    static function(int $count) use (&$missing): void {
                        $missing += $count;
                    },
                );
            } finally {
                // Also when a later package has broken the step.
                if (0 < $failed) {
                    $jobLogger->warning('Some archives could not be deleted.', [
                        'run_id'      => $runId,
                        'failed'      => $failed,
                        'first_path'  => $firstPath,
                        'first_error' => $firstError,
                    ]);
                }

                // Expected after an interrupted step; otherwise the storage may be unmounted or misconfigured.
                if (0 < $missing) {
                    $jobLogger->warning('Some listed archives were already missing in the storage.', [
                        'run_id'  => $runId,
                        'missing' => $missing,
                    ]);
                }
            }

            if (! $state instanceof StorageMaintenance) {
                return JobResult::success([
                    'outcome' => 'skipped',
                ]);
            }

            if (StorageMaintenance::STATUS_CLEANED !== $state->status()) {
                return JobResult::deferred(1);
            }

            $totals = [
                'run_id'        => $runId,
                'deleted_count' => $state->deletedCount(),
                'deleted_bytes' => $state->deletedBytes(),
                'kept_count'    => $state->keptCount(),
                'failed_count'  => $state->failedCount(),
            ];
            // Once per run: a repeated job gets here again and writes the event if it is still missing.
            $this->auditApiFacade->recordOnce(self::COMPLETED_EVENT . ':' . $runId, self::COMPLETED_EVENT, $totals);

            return JobResult::success($totals);
        } catch (Throwable $throwable) {
            $jobLogger->error('Archive storage cleanup step failed.', [
                'run_id' => $runId,
                'error'  => $throwable->getMessage(),
            ]);

            return JobResult::failure($throwable->getMessage());
        }
    }
}
