<?php

declare(strict_types=1);

namespace Packio\Source\Application\Service;

use Packio\Source\Application\Command\SourceCommandService;
use Packio\Source\Application\Dto\SourceDeletionExecutionResult;
use Packio\Source\Application\Exception\SourceDeletionExecutionLeaseLostException;
use Packio\Source\Application\Port\SourceDeleteArtifactsPort;
use Packio\Source\Domain\Entity\Source;
use Packio\Source\Domain\Repository\SourceRepositoryInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function count;
use function is_array;
use function trim;

final readonly class SourceDeletionExecutionService implements SourceDeletionExecutionInterface
{
    /** Seconds to wait after each failed webhook removal; the attempt after the last one is final. */
    private const array RETRY_DELAYS = [
        1 => 5,
        2 => 25,
        3 => 125,
        4 => 625,
    ];

    public function __construct(
        private SourceCommandService $sourceCommandService,
        private SourceDeleteArtifactsPort $sourceDeleteArtifactsPort,
        private SourceDeletionExecutionLeaseInterface $sourceDeletionExecutionLease,
        private SourceRepositoryInterface $sourceRepository,
    ) {}

    public function execute(
        string $sourceId,
        string $organizationId,
        string $deletionRunId,
        string $origin,
        LoggerInterface $jobLogger
    ): SourceDeletionExecutionResult {
        $deletionRunId = trim($deletionRunId);
        $context       = [
            'source_id'       => $sourceId,
            'organization_id' => $organizationId,
            'deletion_run_id' => $deletionRunId,
        ];
        if ('' === $deletionRunId) {
            $jobLogger->warning('Skipping source deletion without a lifecycle generation.', $context);

            return new SourceDeletionExecutionResult(SourceDeletionOutcome::StaleLease, [
                ...$context,
                'stale_generation' => true,
            ]);
        }

        $acquired = false;

        try {
            $acquired = $this->sourceDeletionExecutionLease->acquire($sourceId, $organizationId, $deletionRunId);
            if (! $acquired) {
                return $this->withoutLease($sourceId, $organizationId, $context, $jobLogger);
            }

            $jobLogger->info('Source deletion execution lease acquired.', $context);
            $source  = $this->sourceRepository->findByIdInOrganization($sourceId, $organizationId);
            $webhook = null;
            $delay   = null;
            $attempt = 0;
            if ($source instanceof Source) {
                $webhook = $this->sourceCommandService->deregisterWebhookBeforeDeletion($source, $deletionRunId);
                if (WebhookDeregistrationOutcome::Temporary === $webhook) {
                    $attempt = $this->failedAttempts($source, $deletionRunId) + 1;
                    $delay   = self::RETRY_DELAYS[$attempt] ?? null;
                    if (null !== $delay) {
                        $this->sourceRepository->updateProviderConfig($source, [
                            ...$source->providerConfig(),
                            Source::WEBHOOK_DEREGISTRATION => [
                                'deletion_run_id' => $deletionRunId,
                                'attempts'        => $attempt,
                            ],
                        ]);
                    }
                }
            }

            // Whatever the provider answered, the attempt may have refreshed an OAuth token. Its one-time
            // refresh token is spent, so rolling this back would break every source of the account.
            $this->sourceDeletionExecutionLease->commit($sourceId, $organizationId, $deletionRunId);
            $acquired = false;

            if (WebhookDeregistrationOutcome::Removed === $webhook) {
                $jobLogger->info('Webhook deregistered', $context);
            }

            if ($source instanceof Source && null !== $delay) {
                $jobLogger->warning('Webhook could not be removed at the provider, the deletion will be retried.', [
                    ...$context,
                    'provider'       => $source->provider(),
                    'repository_url' => $source->canonicalUrl(),
                    'webhook_id'     => $source->providerConfig()['webhook_external_id'] ?? '',
                    'attempt'        => $attempt,
                    'max_attempts'   => count(self::RETRY_DELAYS) + 1,
                    'delay_seconds'  => $delay,
                ]);

                return new SourceDeletionExecutionResult(SourceDeletionOutcome::Deferred, $context, deferSeconds: $delay);
            }

            $acquired = $this->sourceDeletionExecutionLease->acquire($sourceId, $organizationId, $deletionRunId);
            if (! $acquired) {
                return $this->withoutLease($sourceId, $organizationId, $context, $jobLogger);
            }

            $this->sourceDeletionExecutionLease->assertHeld($sourceId, $organizationId, $deletionRunId);
            $artifacts = $this->sourceDeleteArtifactsPort->deleteRelatedArtifacts($sourceId, $organizationId, $deletionRunId, $origin);
            foreach ($artifacts->archiveCleanupWarnings as $warning) {
                $jobLogger->warning('Archive cleanup could not be scheduled.', [...$context, ...$warning]);
            }

            $this->sourceDeletionExecutionLease->assertHeld($sourceId, $organizationId, $deletionRunId);
            $result = $this->sourceCommandService->deleteSourceAfterWebhookCleanup($sourceId, $organizationId, $deletionRunId, $webhook);
            if ($result['source_found'] && ! $result['deleted']) {
                $acquired = false;
                $this->sourceDeletionExecutionLease->rollback($sourceId, $organizationId, $deletionRunId);

                return new SourceDeletionExecutionResult(SourceDeletionOutcome::Blocked, $result, 'Source could not be deleted.');
            }

            $this->sourceDeletionExecutionLease->commit($sourceId, $organizationId, $deletionRunId);
            $acquired = false;
            if (null !== $result['leftover_webhook']) {
                $jobLogger->warning('Webhook was left at the provider and has to be deleted there.', [
                    ...$context,
                    ...$result['leftover_webhook'],
                ]);
            }
            $outcome = $result['source_found'] ? SourceDeletionOutcome::Deleted : SourceDeletionOutcome::AlreadyDeleted;
            $jobLogger->info('Source deletion completed', [
                ...$context,
                'outcome' => $outcome->value,
            ]);

            return new SourceDeletionExecutionResult($outcome, [
                ...$result,
                'artifacts' => $artifacts->toArray(),
            ]);
        } catch (Throwable $error) {
            if ($acquired) {
                $this->sourceDeletionExecutionLease->rollback($sourceId, $organizationId, $deletionRunId);
            }

            // A lost PostgreSQL session requires worker restart and reconciliation.
            // It must never be converted to an ordinary retry or a stale no-op.
            if ($error instanceof SourceDeletionExecutionLeaseLostException) {
                throw $error;
            }
            $jobLogger->error('Source deletion failed', [
                ...$context,
                'error' => $error->getMessage(),
            ]);

            return new SourceDeletionExecutionResult(SourceDeletionOutcome::RetryableFailure, $context, $error->getMessage());
        }
    }

    /** @param array{source_id: string, organization_id: string, deletion_run_id: string} $context */
    private function withoutLease(
        string $sourceId,
        string $organizationId,
        array $context,
        LoggerInterface $jobLogger,
    ): SourceDeletionExecutionResult {
        if (! $this->sourceRepository->findByIdInOrganization($sourceId, $organizationId) instanceof Source) {
            return new SourceDeletionExecutionResult(SourceDeletionOutcome::AlreadyDeleted, [
                ...$context,
                'source_found' => false,
                'deleted'      => true,
            ]);
        }
        $jobLogger->warning('Skipping source deletion because the execution lease is unavailable or the generation is stale.', $context);

        return new SourceDeletionExecutionResult(SourceDeletionOutcome::StaleLease, [
            ...$context,
            'stale_generation' => true,
        ]);
    }

    private function failedAttempts(Source $source, string $deletionRunId): int
    {
        $counter = $source->providerConfig()[Source::WEBHOOK_DEREGISTRATION] ?? null;

        return is_array($counter) && $deletionRunId === ($counter['deletion_run_id'] ?? null)
            ? (int) ($counter['attempts'] ?? 0)
            : 0;
    }
}
