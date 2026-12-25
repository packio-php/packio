<?php

declare(strict_types=1);

namespace Packio\Organization\Infrastructure\Adapter;

use Packio\Identity\Api\IdentityApiFacadeInterface;
use Packio\Organization\Application\Port\IdentityServicePort;
use Packio\Shared\Domain\Organization\ActorContext;

final readonly class IdentityServiceAdapter implements IdentityServicePort
{
    public function __construct(private IdentityApiFacadeInterface $identityApiFacade) {}

    public function registryTokensByUser(string $organizationId): array
    {
        $tokens = [];
        foreach ($this->identityApiFacade->registryAccessTokensForOrganization($organizationId) as $registryAccessTokenDto) {
            $tokens[$registryAccessTokenDto->ownerUserId][] = [
                'id'           => $registryAccessTokenDto->id,
                'name'         => $registryAccessTokenDto->name,
                'last_used_at' => $registryAccessTokenDto->lastUsedAt,
            ];
        }

        return $tokens;
    }

    public function revokeRegistryTokensOfUser(ActorContext $actorContext, string $userId, string $reason): int
    {
        return $this->identityApiFacade->revokeRegistryAccessTokensOfUserInContext($actorContext, $userId, $reason);
    }

    public function revokeRegistryTokensForOrganization(string $organizationId): int
    {
        return $this->identityApiFacade->revokeRegistryTokensForOrganization($organizationId);
    }
}
