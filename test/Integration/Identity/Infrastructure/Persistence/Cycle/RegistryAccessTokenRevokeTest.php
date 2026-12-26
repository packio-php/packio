<?php

declare(strict_types=1);

namespace PackioTest\Integration\Identity\Infrastructure\Persistence\Cycle;

use Packio\Identity\Api\IdentityApiFacadeInterface;
use Packio\Identity\Application\Command\IdentityCommandService;
use Packio\Identity\Application\Command\RegistryActorContext;
use Packio\Organization\Api\OrganizationApiFacadeInterface;
use PackioTest\Support\Base\IntegrationTestCase;
use PHPUnit\Framework\Attributes\Test;
use Ramsey\Uuid\Uuid;

final class RegistryAccessTokenRevokeTest extends IntegrationTestCase
{
    #[Test]
    public function anOwnerRevokesATokenIssuedBySomeoneElse(): void
    {
        [$organizationId, $issuerId] = $this->createOwner();
        [, $otherOwnerId]            = $this->createOwner();
        $commands                    = $this->getService(IdentityCommandService::class);
        $issued                      = $commands->issueRegistryTokenForUser($organizationId, $issuerId, 'Deploy');
        $context                     = new RegistryActorContext($organizationId, $otherOwnerId, 'owner');

        self::assertTrue($commands->revokeRegistryAccessTokenInContext($context, $issued->id));
        self::assertNull($this->getService(IdentityApiFacadeInterface::class)->authenticateRegistryAccessToken($issued->plainTextToken));
        self::assertFalse($commands->revokeRegistryAccessTokenInContext($context, $issued->id));
    }

    #[Test]
    public function aTokenOfAnotherOrganizationIsNotFound(): void
    {
        [$organizationId, $userId]           = $this->createOwner();
        [$otherOrganizationId, $otherUserId] = $this->createOwner();
        $commands                            = $this->getService(IdentityCommandService::class);
        $issued                              = $commands->issueRegistryTokenForUser($organizationId, $userId, 'Deploy');

        self::assertFalse($commands->revokeRegistryAccessTokenInContext(
            new RegistryActorContext($otherOrganizationId, $otherUserId, 'owner'),
            $issued->id,
        ));
        self::assertNotNull($this->getService(IdentityApiFacadeInterface::class)->authenticateRegistryAccessToken($issued->plainTextToken));
    }

    #[Test]
    public function anotherOwnerStillCannotRegenerateTheToken(): void
    {
        [$organizationId, $issuerId] = $this->createOwner();
        [, $otherOwnerId]            = $this->createOwner();
        $commands                    = $this->getService(IdentityCommandService::class);
        $issued                      = $commands->issueRegistryTokenForUser($organizationId, $issuerId, 'Deploy');

        self::assertTrue($commands->regenerateRegistryAccessTokenInContext(
            new RegistryActorContext($organizationId, $otherOwnerId, 'owner'),
            $issued->id,
        )->isNotFound());
        self::assertNotNull($this->getService(IdentityApiFacadeInterface::class)->authenticateRegistryAccessToken($issued->plainTextToken));
    }

    /** @return array{string, string} */
    private function createOwner(): array
    {
        $user         = $this->getService(IdentityApiFacadeInterface::class)->createUser(Uuid::uuid7()->toString() . '@example.test', 'Owner', 'Password1!');
        $organization = $this->getService(OrganizationApiFacadeInterface::class)->registerOrganization(Uuid::uuid7()->toString(), $user->id);

        return [$organization->id, $user->id];
    }
}
