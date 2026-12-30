<?php

declare(strict_types=1);

namespace Packio\Registry\Infrastructure\Adapter;

use Packio\Registry\Application\Port\JobSchedulerPort;
use Packio\Worker\Api\JobApiFacadeInterface;

use function in_array;

final readonly class WorkerJobSchedulerAdapter implements JobSchedulerPort
{
    public function __construct(private JobApiFacadeInterface $jobApiFacade) {}

    /**
     * @param array<string, mixed> $payload
     */
    public function enqueue(string $organizationId, string $type, array $payload, int $maxAttempts = 3): string
    {
        return $this->jobApiFacade->enqueue($organizationId, $type, $payload, maxAttempts: $maxAttempts)->id;
    }

    public function isActive(string $jobId): bool
    {
        return in_array($this->jobApiFacade->findById($jobId)?->status, ['pending', 'running'], true);
    }
}
