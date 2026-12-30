<?php

declare(strict_types=1);

namespace Packio\Registry\Application\Port;

interface JobSchedulerPort
{
    /**
     * @param array<string, mixed> $payload
     *
     * @return string the job id
     */
    public function enqueue(string $organizationId, string $type, array $payload, int $maxAttempts = 3): string;

    /** True while the job is pending (retries and deferrals included) or running. */
    public function isActive(string $jobId): bool;
}
