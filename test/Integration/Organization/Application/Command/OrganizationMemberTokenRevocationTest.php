<?php

declare(strict_types=1);

namespace PackioTest\Integration\Organization\Application\Command;

use Closure;
use Packio\Audit\Api\AuditApiFacadeInterface;
use Packio\Identity\Api\Dto\RegistryAccessTokenDto;
use Packio\Identity\Api\IdentityApiFacadeInterface;
use Packio\Identity\Application\Command\IdentityCommandService;
use Packio\Identity\Application\Port\AuditRecorderPort;
use Packio\Identity\Infrastructure\Adapter\AuditRecorderAdapter;
use Packio\Organization\Api\Exception\OrganizationMembershipException;
use Packio\Organization\Api\OrganizationApiFacadeInterface;
use Packio\Shared\Domain\Organization\ActorContext;
use PackioTest\Support\Base\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Ramsey\Uuid\Uuid;
use RuntimeException;

use function array_map;
use function sort;

final class OrganizationMemberTokenRevocationTest extends IntegrationTestCase
{
    #[Test]
    #[DataProvider('actions')]
    public function theChosenRevocationRemovesOnlyThatUsersTokensOfThisOrganization(string $action): void
    {
        [$organizationId, $actorId, $userId, $memberId] = $this->createOrganizationWithSecondOwner();
        [$otherOrganizationId]                          = $this->createOrganizationWithSecondOwner();
        $this->issue($organizationId, $userId, 'Deploy');
        $this->issue($organizationId, $userId, 'CI');
        $this->issue($organizationId, $actorId, 'Kept');
        $this->issue($otherOrganizationId, $userId, 'Elsewhere');

        $this->act($action, $organizationId, $actorId, $memberId, true);

        self::assertSame($this->expectedRole($action), $this->role($organizationId, $userId));
        self::assertSame(['Kept'], $this->tokenNames($organizationId));
        self::assertSame(['Elsewhere'], $this->tokenNames($otherOrganizationId));
        $entries = $this->getService(AuditApiFacadeInterface::class)->recentByOrganization($organizationId);
        self::assertCount(2, $entries);
        foreach ($entries as $entry) {
            self::assertSame('registry_token.revoked', $entry->event);
            self::assertSame($actorId, $entry->actorId);
            self::assertSame('remove' === $action ? 'member_removed' : 'member_demoted', $entry->context['reason']);
            self::assertSame($userId, $entry->context['owner_user_id']);
        }
    }

    #[Test]
    #[DataProvider('actions')]
    public function tokensStayWithoutTheChoice(string $action): void
    {
        [$organizationId, $actorId, $userId, $memberId] = $this->createOrganizationWithSecondOwner();
        $this->issue($organizationId, $userId, 'Deploy');

        $this->act($action, $organizationId, $actorId, $memberId, false);

        self::assertSame($this->expectedRole($action), $this->role($organizationId, $userId));
        self::assertSame(['Deploy'], $this->tokenNames($organizationId));
        self::assertSame([], $this->getService(AuditApiFacadeInterface::class)->recentByOrganization($organizationId));
    }

    #[Test]
    public function removingAPlainMemberRevokesTokensIssuedWhileTheyWereAnOwner(): void
    {
        [$organizationId, $actorId, $userId, $memberId] = $this->createOrganizationWithSecondOwner();
        $this->issue($organizationId, $userId, 'Deploy');
        $this->act('demote', $organizationId, $actorId, $memberId, false);

        $this->act('remove', $organizationId, $actorId, $memberId, true);

        self::assertNull($this->role($organizationId, $userId));
        self::assertSame([], $this->tokenNames($organizationId));
    }

    #[Test]
    public function theChoiceIsHonouredWhenAnotherOwnerHasAlreadyDemotedTheUser(): void
    {
        [$organizationId, $actorId, $userId, $memberId] = $this->createOrganizationWithSecondOwner();
        $this->issue($organizationId, $userId, 'Deploy');
        $this->act('demote', $organizationId, $actorId, $memberId, false);

        $this->act('demote', $organizationId, $actorId, $memberId, true);

        self::assertSame('member', $this->role($organizationId, $userId));
        self::assertSame([], $this->tokenNames($organizationId));
    }

    #[Test]
    public function promotionIgnoresTheChoice(): void
    {
        [$organizationId, $actorId, $userId, $memberId] = $this->createOrganizationWithSecondOwner();
        $this->issue($organizationId, $userId, 'Deploy');
        $this->act('demote', $organizationId, $actorId, $memberId, false);

        $this->getService(OrganizationApiFacadeInterface::class)->updateMemberRoleInContext(
            new ActorContext($organizationId, $actorId, 'owner'),
            $memberId,
            'owner',
            true,
        );

        self::assertSame('owner', $this->role($organizationId, $userId));
        self::assertSame(['Deploy'], $this->tokenNames($organizationId));
    }

    #[Test]
    #[DataProvider('actions')]
    public function aRefusedActionChangesNothing(string $action): void
    {
        $organizations  = $this->getService(OrganizationApiFacadeInterface::class);
        $userId         = $this->getService(IdentityApiFacadeInterface::class)->createUser(Uuid::uuid7()->toString() . '@example.test', 'Owner', 'Password1!')->id;
        $organizationId = $organizations->registerOrganization(Uuid::uuid7()->toString(), $userId)->id;
        $memberId       = (string) $organizations->findMembership($organizationId, $userId)?->id;
        $this->issue($organizationId, $userId, 'Deploy');

        // The last owner, then the actor themselves.
        foreach ([Uuid::uuid7()->toString(), $userId] as $actorId) {
            try {
                $this->act($action, $organizationId, $actorId, $memberId, true);
                self::fail('The action was not refused.');
            } catch (OrganizationMembershipException) {
                self::assertSame('owner', $this->role($organizationId, $userId));
                self::assertSame(['Deploy'], $this->tokenNames($organizationId));
            }
        }
    }

    #[Test]
    #[DataProvider('actions')]
    public function aFailedRevocationRollsEverythingBackAndCanBeRepeated(string $action): void
    {
        $recorder = new class(fn (): AuditApiFacadeInterface => $this->getService(AuditApiFacadeInterface::class)) implements AuditRecorderPort {
            private int $calls = 0;

            public function __construct(private readonly Closure $audit) {}

            public function record(
                string $event,
                array $context,
                string $organizationId,
                string $actorId,
                string $subjectType,
                string $subjectId,
            ): void {
                // Fail on the second token, when one deletion and one entry are already written.
                if (2 === ++$this->calls) {
                    throw new RuntimeException('Audit is down.');
                }

                new AuditRecorderAdapter(($this->audit)())->record($event, $context, $organizationId, $actorId, $subjectType, $subjectId);
            }
        };
        $this->serviceOverrides[AuditRecorderPort::class] = $recorder;
        $this->rebuildContainer();

        [$organizationId, $actorId, $userId, $memberId] = $this->createOrganizationWithSecondOwner();
        $this->issue($organizationId, $userId, 'Deploy');
        $this->issue($organizationId, $userId, 'CI');

        try {
            $this->act($action, $organizationId, $actorId, $memberId, true);
            self::fail('The failure was swallowed.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('Audit is down.', $runtimeException->getMessage());
        }

        self::assertSame('owner', $this->role($organizationId, $userId));
        self::assertSame(['CI', 'Deploy'], $this->tokenNames($organizationId));
        self::assertSame([], $this->getService(AuditApiFacadeInterface::class)->recentByOrganization($organizationId));

        $this->act($action, $organizationId, $actorId, $memberId, true);

        self::assertSame($this->expectedRole($action), $this->role($organizationId, $userId));
        self::assertSame([], $this->tokenNames($organizationId));
        self::assertCount(2, $this->getService(AuditApiFacadeInterface::class)->recentByOrganization($organizationId));
    }

    /** @return iterable<string, array{string}> */
    public static function actions(): iterable
    {
        yield 'removal' => ['remove'];

        yield 'demotion' => ['demote'];
    }

    private function act(
        string $action,
        string $organizationId,
        string $actorId,
        string $memberId,
        bool $revoke
    ): void {
        $organizations = $this->getService(OrganizationApiFacadeInterface::class);
        $actorContext  = new ActorContext($organizationId, $actorId, 'owner');
        if ('remove' === $action) {
            $organizations->removeMemberInContext($actorContext, $memberId, $revoke);

            return;
        }

        $organizations->updateMemberRoleInContext($actorContext, $memberId, 'member', $revoke);
    }

    private function expectedRole(string $action): ?string
    {
        return 'remove' === $action ? null : 'member';
    }

    private function role(string $organizationId, string $userId): ?string
    {
        return $this->getService(OrganizationApiFacadeInterface::class)->findMembership($organizationId, $userId)?->role;
    }

    /** @return list<string> */
    private function tokenNames(string $organizationId): array
    {
        $names = array_map(
            static fn (RegistryAccessTokenDto $registryAccessTokenDto): string => $registryAccessTokenDto->name,
            $this->getService(IdentityApiFacadeInterface::class)->registryAccessTokensForOrganization($organizationId),
        );
        sort($names);

        return $names;
    }

    private function issue(string $organizationId, string $userId, string $name): void
    {
        $this->getService(IdentityCommandService::class)->issueRegistryTokenForUser($organizationId, $userId, $name);
    }

    /** @return array{string, string, string, string} organization, acting owner, other owner, other owner's membership */
    private function createOrganizationWithSecondOwner(): array
    {
        $organizations  = $this->getService(OrganizationApiFacadeInterface::class);
        $actorId        = $this->getService(IdentityApiFacadeInterface::class)->createUser(Uuid::uuid7()->toString() . '@example.test', 'Owner', 'Password1!')->id;
        $userId         = $this->getService(IdentityApiFacadeInterface::class)->createUser(Uuid::uuid7()->toString() . '@example.test', 'Owner', 'Password1!')->id;
        $organizationId = $organizations->registerOrganization(Uuid::uuid7()->toString(), $actorId)->id;
        $memberId       = $organizations->addMember($organizationId, $userId, 'owner')->id;

        return [$organizationId, $actorId, $userId, $memberId];
    }
}
