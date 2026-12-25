<?php

declare(strict_types=1);

namespace PackioTest\Unit\Identity\Application\Command;

use Common\Branding\BrandingConfig;
use Packio\Identity\Application\Command\IdentityCommandService;
use Packio\Identity\Application\Command\RegistryActorContext;
use Packio\Identity\Application\Command\RegistryTokenCommandService;
use Packio\Identity\Application\Port\AuditRecorderPort;
use Packio\Identity\Application\Security\RegistryAccessTokenSecrets;
use Packio\Identity\Application\Validator\PasswordValidator;
use Packio\Identity\Domain\Entity\RegistryAccessToken;
use Packio\Identity\Domain\Entity\User;
use Packio\Identity\Domain\Repository\RegistryAccessTokenRepositoryInterface;
use Packio\Identity\Domain\Repository\UserOAuthAccountRepositoryInterface;
use Packio\Identity\Domain\Repository\UserRepositoryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use ReflectionClass;
use RuntimeException;
use Sirix\Cycle\Extension\Exception\RepositoryPersistException;

#[CoversClass(IdentityCommandService::class)]
final class IdentityCommandServiceTest extends TestCase
{
    #[Test]
    public function revokingATokenRecordsWhoseTokenWasRevoked(): void
    {
        $token  = RegistryAccessToken::issue('org-1', 'issuer-1', 'Deploy', 'hash', 'rt_abc...1234', []);
        $token->setIdentifier(Uuid::uuid7());
        $tokens = $this->createMock(RegistryAccessTokenRepositoryInterface::class);
        $tokens->expects(self::once())->method('findByIdInOrganization')->with('token-1', 'org-1')->willReturn($token);
        $tokens->expects(self::once())->method('deleteAndFlush')->with($token);

        $audit = $this->createMock(AuditRecorderPort::class);
        $audit->expects(self::once())->method('record')->with(
            'registry_token.revoked',
            [
                'token_id'      => $token->getIdentifier()->toString(),
                'token_name'    => 'Deploy',
                'owner_user_id' => 'issuer-1',
                'reason'        => 'manual',
            ],
            'org-1',
            'actor-1',
            'registry_token',
            $token->getIdentifier()->toString(),
        );

        self::assertTrue($this->revokingService($tokens, $audit)->revokeRegistryAccessTokenInContext(
            new RegistryActorContext('org-1', 'actor-1', 'owner'),
            'token-1',
        ));
    }

    #[Test]
    public function revokingAMissingTokenRecordsNothing(): void
    {
        $audit = $this->createMock(AuditRecorderPort::class);
        $audit->expects(self::never())->method('record');

        self::assertFalse($this->revokingService($this->createStub(RegistryAccessTokenRepositoryInterface::class), $audit)->revokeRegistryAccessTokenInContext(
            new RegistryActorContext('org-1', 'actor-1', 'owner'),
            'token-1',
        ));
    }

    #[Test]
    public function aMemberCannotRevokeATokenInContext(): void
    {
        $tokens = $this->createMock(RegistryAccessTokenRepositoryInterface::class);
        $tokens->expects(self::never())->method('deleteAndFlush');

        $this->expectException(RuntimeException::class);

        $this->revokingService($tokens, $this->createStub(AuditRecorderPort::class))->revokeRegistryAccessTokenInContext(
            new RegistryActorContext('org-1', 'actor-1', 'member'),
            'token-1',
        );
    }

    #[Test]
    public function registerUserReturnsNullWhenAConcurrentInsertTookTheEmail(): void
    {
        $user = User::register('dup@example.test', 'Other', 'hash', ['user']);

        $users = $this->createMock(UserRepositoryInterface::class);
        $users->expects(self::exactly(2))->method('findByEmail')->willReturnOnConsecutiveCalls(null, $user);
        $users->expects(self::once())->method('save')->willThrowException(new RepositoryPersistException('duplicate'));

        $identityCommandService = new IdentityCommandService(
            $users,
            new ReflectionClass(RegistryTokenCommandService::class)->newInstanceWithoutConstructor(),
            $this->createStub(UserOAuthAccountRepositoryInterface::class),
            new PasswordValidator(),
        );

        self::assertNull($identityCommandService->registerUser('dup@example.test', 'Name', 'Secret#123'));
    }

    private function revokingService(RegistryAccessTokenRepositoryInterface $tokens, AuditRecorderPort $audit): IdentityCommandService
    {
        return new IdentityCommandService(
            $this->createStub(UserRepositoryInterface::class),
            new RegistryTokenCommandService(
                $tokens,
                new ReflectionClass(BrandingConfig::class)->newInstanceWithoutConstructor(),
                new ReflectionClass(RegistryAccessTokenSecrets::class)->newInstanceWithoutConstructor(),
                $audit,
            ),
            $this->createStub(UserOAuthAccountRepositoryInterface::class),
            new PasswordValidator(),
        );
    }
}
