<?php

declare(strict_types=1);

namespace Packio\Identity\Application\Port;

interface AuditRecorderPort
{
    /**
     * @param array<string, mixed> $context
     */
    public function record(
        string $event,
        array $context,
        string $organizationId,
        string $actorId,
        string $subjectType,
        string $subjectId,
    ): void;
}
