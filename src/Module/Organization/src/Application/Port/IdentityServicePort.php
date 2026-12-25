<?php

declare(strict_types=1);

namespace Packio\Organization\Application\Port;

use Packio\Shared\Domain\Organization\ActorContext;

interface IdentityServicePort
{
    /**
     * @return array<string, list<array{id: string, name: string, last_used_at: string}>> keyed by issuer user id
     */
    public function registryTokensByUser(string $organizationId): array;

    public function revokeRegistryTokensOfUser(ActorContext $actorContext, string $userId, string $reason): int;

    public function revokeRegistryTokensForOrganization(string $organizationId): int;
}
