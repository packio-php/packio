<?php

declare(strict_types=1);

namespace Packio\Identity\Infrastructure\Adapter;

use Packio\Audit\Api\AuditApiFacadeInterface;
use Packio\Identity\Application\Port\AuditRecorderPort;

final readonly class AuditRecorderAdapter implements AuditRecorderPort
{
    public function __construct(private AuditApiFacadeInterface $auditApiFacade) {}

    public function record(
        string $event,
        array $context,
        string $organizationId,
        string $actorId,
        string $subjectType,
        string $subjectId,
    ): void {
        $this->auditApiFacade->record(
            $event,
            $context,
            organizationId: $organizationId,
            actorId: $actorId,
            subjectType: $subjectType,
            subjectId: $subjectId,
        );
    }
}
