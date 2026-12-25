<?php

declare(strict_types=1);

namespace PackioTest\Unit\Source\Application\Command;

use Common\Provider\SourceProviderMetadataCatalog;
use Common\Security\SecretEncryptorInterface;
use Common\Security\SodiumSecretEncryptor;
use Packio\Shared\Domain\Organization\ActorContext;
use Packio\Source\Api\Exception\SourceInputException;
use Packio\Source\Application\Command\AuthorizeProviderCommand;
use Packio\Source\Application\Command\RegisterSourceCommand;
use Packio\Source\Application\Command\SourceCommandService;
use Packio\Source\Application\Command\SourceMaintenanceService;
use Packio\Source\Application\Dto\SourceOAuthAuthorizationData;
use Packio\Source\Application\Exception\SourceOAuthAuthorizationException;
use Packio\Source\Application\Port\AuditRecorderPort;
use Packio\Source\Application\Provider\SourceProviderRegistryInterface;
use Packio\Source\Application\Security\ProviderAuthorizationFactory;
use Packio\Source\Application\Security\ProviderAuthorizationSecrets;
use Packio\Source\Application\Security\SourceWebhookSecrets;
use Packio\Source\Application\Service\SourceOAuthAccountOwnershipDecision;
use Packio\Source\Application\Service\SourceOAuthAccountOwnershipVerifierInterface;
use Packio\Source\Application\Service\WebhookAutoRegistrationService;
use Packio\Source\Application\Service\WebhookDeregistrationOutcome;
use Packio\Source\Application\Service\WebhookRegistrarInterface;
use Packio\Source\Application\Service\WebhookRegistrarRegistryInterface;
use Packio\Source\Domain\Entity\ProviderAuthorization;
use Packio\Source\Domain\Entity\Source;
use Packio\Source\Domain\Entity\SourceProviderInstance;
use Packio\Source\Domain\Repository\ProviderAuthorizationRepositoryInterface;
use Packio\Source\Domain\Repository\SourceProviderInstanceCleanupRepositoryInterface;
use Packio\Source\Domain\Repository\SourceProviderInstanceRepositoryInterface;
use Packio\Source\Domain\Repository\SourceRepositoryInterface;
use Packio\Source\Domain\Service\SourceAuthorizationStrategyResolver;
use PackioTest\Support\Fake\InertSourceCollaborators;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

#[CoversClass(SourceCommandService::class)]
#[AllowMockObjectsWithoutExpectations]
final class SourceCommandServiceOAuthAuthorizationTest extends TestCase
{
    use InertSourceCollaborators;

    /** @var MockObject&SourceRepositoryInterface */
    private MockObject $sourceRepository;

    /** @var MockObject&ProviderAuthorizationRepositoryInterface */
    private MockObject $providerAuthorizationRepository;

    /** @var MockObject&SourceOAuthAccountOwnershipVerifierInterface */
    private MockObject $sourceOAuthAccountOwnershipVerifier;

    /** @var MockObject&SecretEncryptorInterface */
    private MockObject $secretEncryptor;

    protected function setUp(): void
    {
        $this->sourceRepository                    = $this->createMock(SourceRepositoryInterface::class);
        $this->providerAuthorizationRepository     = $this->createMock(ProviderAuthorizationRepositoryInterface::class);
        $this->sourceOAuthAccountOwnershipVerifier = $this->createMock(SourceOAuthAccountOwnershipVerifierInterface::class);
        $this->secretEncryptor                     = $this->createMock(SecretEncryptorInterface::class);
        $this->secretEncryptor->method('encrypt')
            ->willReturnCallback(static fn (string $secret): string => 'enc_' . $secret)
        ;
    }

    #[Test]
    public function authorizesProviderFromSourceOAuthDecisionPayload(): void
    {
        $actorContext = new ActorContext('org-1', 'user-1', 'owner');
        $this->sourceOAuthAccountOwnershipVerifier->expects(self::once())
            ->method('verify')
            ->with($actorContext, 'user-1', 'github', 'soa-1')
            ->willReturn(SourceOAuthAccountOwnershipDecision::allowed(new SourceOAuthAuthorizationData(
                sourceOAuthAccountId: 'soa-1',
                accessToken: 'decrypted_source_token',
                providerUsername: 'ghuser',
                providerEmail: 'gh@example.com',
            )))
        ;

        $this->providerAuthorizationRepository->expects(self::once())
            ->method('save')
            ->with(self::callback(static function(ProviderAuthorization $providerAuthorization): bool {
                self::assertSame('org-1', $providerAuthorization->organizationId());
                self::assertSame('github', $providerAuthorization->provider());
                self::assertSame('oauth2', $providerAuthorization->authStrategy());
                self::assertSame('ghuser', $providerAuthorization->accountName());
                self::assertSame('soa-1', $providerAuthorization->sourceOAuthAccountId());
                self::assertSame('enc_decrypted_source_token', $providerAuthorization->secret());

                return true;
            }))
            ->willReturnCallback(static fn (ProviderAuthorization $providerAuthorization): ProviderAuthorization => $providerAuthorization)
        ;

        $providerAuthorization = $this->commandService()->authorizeProviderFromSourceOAuth(
            $actorContext,
            'user-1',
            'github',
            'soa-1',
        );

        self::assertSame('soa-1', $providerAuthorization->sourceOAuthAccountId());
    }

    #[Test]
    public function authorizesSourceOAuthWithProviderInstanceOnlyInCurrentOrganization(): void
    {
        $providerInstanceId     = '00000000-0000-0000-0000-000000000901';
        $actorContext           = new ActorContext('org-1', 'user-1', 'owner');
        $sourceProviderInstance = SourceProviderInstance::create(
            organizationId: 'org-1',
            providerType: SourceProviderInstance::PROVIDER_GITLAB_SELF_HOSTED,
            label: 'Company GitLab',
            baseUrl: 'https://gitlab.company.test',
            clientId: 'client-id',
            clientSecret: null,
            authMode: SourceProviderInstance::AUTH_MODE_OAUTH2,
            createdByUserId: 'user-1',
        );
        $sourceProviderInstance->setIdentifier(Uuid::fromString($providerInstanceId));

        $this->sourceOAuthAccountOwnershipVerifier->expects(self::once())
            ->method('verify')
            ->with($actorContext, 'user-1', SourceProviderInstance::PROVIDER_GITLAB_SELF_HOSTED, 'soa-1')
            ->willReturn(SourceOAuthAccountOwnershipDecision::allowed(new SourceOAuthAuthorizationData(
                sourceOAuthAccountId: 'soa-1',
                accessToken: 'decrypted_source_token',
                providerUsername: 'gitlab-user',
                providerEmail: 'gitlab@example.test',
                providerInstanceId: $providerInstanceId,
                providerBaseUrl: 'https://wrong.example.test',
            )))
        ;
        $sourceProviderInstanceRepository = $this->createMock(SourceProviderInstanceRepositoryInterface::class);
        $sourceProviderInstanceRepository->expects(self::once())
            ->method('findActiveByIdInOrganization')
            ->with($providerInstanceId, 'org-1')
            ->willReturn($sourceProviderInstance)
        ;

        $this->providerAuthorizationRepository->expects(self::once())
            ->method('save')
            ->with(self::callback(static function(ProviderAuthorization $providerAuthorization) use ($providerInstanceId): bool {
                self::assertSame('org-1', $providerAuthorization->organizationId());
                self::assertSame(SourceProviderInstance::PROVIDER_GITLAB_SELF_HOSTED, $providerAuthorization->provider());
                self::assertSame('oauth2', $providerAuthorization->authStrategy());
                self::assertSame($providerInstanceId, $providerAuthorization->providerInstanceId());
                self::assertSame('https://gitlab.company.test', $providerAuthorization->configuration()['base_url'] ?? null);
                self::assertSame($providerInstanceId, $providerAuthorization->configuration()['provider_instance_id'] ?? null);

                return true;
            }))
            ->willReturnCallback(static fn (ProviderAuthorization $providerAuthorization): ProviderAuthorization => $providerAuthorization)
        ;

        $providerAuthorization = $this->commandService(
            sourceProviderInstanceRepository: $sourceProviderInstanceRepository,
        )->authorizeProviderFromSourceOAuth(
            $actorContext,
            'user-1',
            SourceProviderInstance::PROVIDER_GITLAB_SELF_HOSTED,
            'soa-1',
        );

        self::assertSame($providerInstanceId, $providerAuthorization->providerInstanceId());
    }

    #[Test]
    public function rejectsSourceOAuthProviderInstanceFromAnotherOrganization(): void
    {
        $providerInstanceId = '00000000-0000-0000-0000-000000000901';
        $actorContext       = new ActorContext('org-2', 'user-1', 'owner');

        $this->sourceOAuthAccountOwnershipVerifier->expects(self::once())
            ->method('verify')
            ->willReturn(SourceOAuthAccountOwnershipDecision::allowed(new SourceOAuthAuthorizationData(
                sourceOAuthAccountId: 'soa-1',
                accessToken: 'decrypted_source_token',
                providerUsername: 'gitlab-user',
                providerEmail: 'gitlab@example.test',
                providerInstanceId: $providerInstanceId,
                providerBaseUrl: 'https://gitlab.org-a.test',
            )))
        ;
        $sourceProviderInstanceRepository = $this->createMock(SourceProviderInstanceRepositoryInterface::class);
        $sourceProviderInstanceRepository->expects(self::once())
            ->method('findActiveByIdInOrganization')
            ->with($providerInstanceId, 'org-2')
            ->willReturn(null)
        ;
        $this->providerAuthorizationRepository->expects(self::never())->method('save');

        $this->expectException(SourceOAuthAuthorizationException::class);
        $this->expectExceptionMessage('Source provider instance is not available.');

        $this->commandService(
            sourceProviderInstanceRepository: $sourceProviderInstanceRepository,
        )->authorizeProviderFromSourceOAuth(
            $actorContext,
            'user-1',
            SourceProviderInstance::PROVIDER_GITLAB_SELF_HOSTED,
            'soa-1',
        );
    }

    #[Test]
    public function sourceOAuthAuthorizationFailureDoesNotCreateProviderAuthorization(): void
    {
        $this->sourceOAuthAccountOwnershipVerifier->expects(self::once())
            ->method('verify')
            ->willReturn(SourceOAuthAccountOwnershipDecision::unavailable())
        ;
        $this->providerAuthorizationRepository->expects(self::never())->method('save');

        $this->expectException(SourceOAuthAuthorizationException::class);
        $this->expectExceptionMessage('Source OAuth account is not available.');

        $this->commandService()->authorizeProviderFromSourceOAuth(
            new ActorContext('org-1', 'user-1', 'owner'),
            'user-1',
            'github',
            'soa-1',
        );
    }

    #[Test]
    public function authorizesGitLabSelfHostedTokenWithProviderInstance(): void
    {
        $providerInstanceId     = '00000000-0000-0000-0000-000000000901';
        $sourceProviderInstance = SourceProviderInstance::create(
            organizationId: 'org-1',
            providerType: SourceProviderInstance::PROVIDER_GITLAB_SELF_HOSTED,
            label: 'Company GitLab',
            baseUrl: 'https://gitlab.company.test',
            clientId: 'client-id',
            clientSecret: null,
            authMode: SourceProviderInstance::AUTH_MODE_OAUTH2_AND_TOKEN,
            createdByUserId: 'user-1',
        );
        $sourceProviderInstance->setIdentifier(Uuid::fromString($providerInstanceId));

        $sourceProviderInstanceRepository = $this->createMock(SourceProviderInstanceRepositoryInterface::class);
        $sourceProviderInstanceRepository->expects(self::once())
            ->method('findActiveByIdInOrganization')
            ->with($providerInstanceId, 'org-1')
            ->willReturn($sourceProviderInstance)
        ;

        $this->providerAuthorizationRepository->expects(self::once())
            ->method('save')
            ->with(self::callback(static function(ProviderAuthorization $providerAuthorization) use ($providerInstanceId): bool {
                self::assertSame('org-1', $providerAuthorization->organizationId());
                self::assertSame('gitlab_self_hosted', $providerAuthorization->provider());
                self::assertSame('gitlab_self_hosted_token', $providerAuthorization->authStrategy());
                self::assertSame($providerInstanceId, $providerAuthorization->providerInstanceId());
                self::assertSame('enc_manual-token', $providerAuthorization->secret());
                self::assertSame('https://gitlab.company.test', $providerAuthorization->configuration()['base_url'] ?? null);
                self::assertSame($providerInstanceId, $providerAuthorization->configuration()['provider_instance_id'] ?? null);

                return true;
            }))
            ->willReturnCallback(static fn (ProviderAuthorization $providerAuthorization): ProviderAuthorization => $providerAuthorization)
        ;

        $authorization = $this->commandService(
            sourceProviderInstanceRepository: $sourceProviderInstanceRepository,
        )->authorizeProviderInContext(
            new ActorContext('org-1', 'user-1', 'owner'),
            new AuthorizeProviderCommand(
                organizationId: 'org-1',
                provider: 'gitlab_self_hosted',
                authorizationStrategy: 'token',
                payload: [
                    'token'                => 'manual-token',
                    'base_url'             => 'https://wrong.example.test',
                    'provider_instance_id' => $providerInstanceId,
                ],
            ),
        );

        self::assertSame($providerInstanceId, $authorization->providerInstanceId());
    }

    #[Test]
    public function authorizesForgejoSelfHostedTokenWithProviderInstance(): void
    {
        $providerInstanceId     = '00000000-0000-0000-0000-000000000902';
        $sourceProviderInstance = $this->providerInstance(SourceProviderInstance::PROVIDER_FORGEJO, 'https://forgejo.company.test/git', $providerInstanceId);

        $sourceProviderInstanceRepository = $this->createMock(SourceProviderInstanceRepositoryInterface::class);
        $sourceProviderInstanceRepository->expects(self::once())
            ->method('findActiveByIdInOrganization')
            ->with($providerInstanceId, 'org-1')
            ->willReturn($sourceProviderInstance)
        ;

        $this->providerAuthorizationRepository->expects(self::once())
            ->method('save')
            ->with(self::callback(static function(ProviderAuthorization $providerAuthorization) use ($providerInstanceId): bool {
                self::assertSame('forgejo_self_hosted', $providerAuthorization->provider());
                self::assertSame('forgejo_self_hosted_token', $providerAuthorization->authStrategy());
                self::assertSame('forgejo.company.test', $providerAuthorization->accountName());
                self::assertSame($providerInstanceId, $providerAuthorization->providerInstanceId());
                self::assertSame('https://forgejo.company.test/git', $providerAuthorization->configuration()['base_url'] ?? null);
                self::assertSame($providerInstanceId, $providerAuthorization->configuration()['provider_instance_id'] ?? null);

                return true;
            }))
            ->willReturnCallback(static fn (ProviderAuthorization $providerAuthorization): ProviderAuthorization => $providerAuthorization)
        ;

        $this->commandService(sourceProviderInstanceRepository: $sourceProviderInstanceRepository)->authorizeProviderInContext(
            new ActorContext('org-1', 'user-1', 'owner'),
            new AuthorizeProviderCommand(
                organizationId: 'org-1',
                provider: 'forgejo_self_hosted',
                authorizationStrategy: 'token',
                payload: [
                    'token'                => 'manual-token',
                    'base_url'             => 'https://wrong.example.test',
                    'provider_instance_id' => $providerInstanceId,
                ],
            ),
        );
    }

    #[Test]
    #[DataProvider('unavailableForgejoInstances')]
    public function rejectsForgejoSelfHostedTokenWithUnavailableProviderInstance(?string $instanceType): void
    {
        $providerInstanceId               = '00000000-0000-0000-0000-000000000902';
        $sourceProviderInstanceRepository = $this->createStub(SourceProviderInstanceRepositoryInterface::class);
        $sourceProviderInstanceRepository->method('findActiveByIdInOrganization')
            ->willReturn(null === $instanceType ? null : $this->providerInstance($instanceType, 'https://forgejo.company.test', $providerInstanceId))
        ;
        $this->providerAuthorizationRepository->expects(self::never())->method('save');

        $this->expectException(SourceInputException::class);
        $this->expectExceptionMessage('Source provider instance is not available.');

        $this->commandService(sourceProviderInstanceRepository: $sourceProviderInstanceRepository)->authorizeProviderInContext(
            new ActorContext('org-1', 'user-1', 'owner'),
            new AuthorizeProviderCommand(
                organizationId: 'org-1',
                provider: 'forgejo_self_hosted',
                authorizationStrategy: 'token',
                payload: [
                    'token'                => 'manual-token',
                    'provider_instance_id' => $providerInstanceId,
                ],
            ),
        );
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function unavailableForgejoInstances(): iterable
    {
        yield 'instance of another type' => [SourceProviderInstance::PROVIDER_GITLAB_SELF_HOSTED];

        // The repository returns only active instances of the current organization.
        yield 'inactive or from another organization' => [null];
    }

    #[Test]
    public function registerSourceRequiresForgejoInstanceWhenOrganizationHasActiveOne(): void
    {
        $providerAuthorization = ProviderAuthorization::authorize(
            organizationId: 'org-1',
            provider: 'forgejo_self_hosted',
            authStrategy: 'forgejo_self_hosted_token',
            configuration: [],
        );
        $this->providerAuthorizationRepository->method('findByIdInOrganization')->willReturn($providerAuthorization);

        $sourceProviderInstanceRepository = $this->createMock(SourceProviderInstanceRepositoryInterface::class);
        $sourceProviderInstanceRepository->expects(self::once())
            ->method('findByOrganization')
            ->with('org-1', 'forgejo_self_hosted')
            ->willReturn([$this->providerInstance(SourceProviderInstance::PROVIDER_FORGEJO, 'https://forgejo.company.test', '00000000-0000-0000-0000-000000000902')])
        ;

        $this->expectException(SourceInputException::class);
        $this->expectExceptionMessage('An active provider instance must be selected for this authorization.');

        $this->commandService(sourceProviderInstanceRepository: $sourceProviderInstanceRepository)->registerSource(new RegisterSourceCommand(
            organizationId: 'org-1',
            provider: 'forgejo_self_hosted',
            resourceId: 'https://forgejo.company.test/team/package',
            name: 'team/package',
            providerAuthorizationId: 'auth-1',
        ));
    }

    #[Test]
    public function deletingAnAuthorizationWithoutSourcesReleasesItsOAuthAccount(): void
    {
        $providerAuthorization = $this->oauthAuthorization('00000000-0000-0000-0000-000000000101');
        $this->providerAuthorizationRepository->method('findByIdInOrganization')->willReturn($providerAuthorization);
        $this->sourceRepository->method('findByProviderAuthorizationId')->willReturn([]);
        $cleanup = $this->createMock(SourceProviderInstanceCleanupRepositoryInterface::class);
        $cleanup->expects(self::once())
            ->method('deleteAuthorization')
            ->with($providerAuthorization)
        ;

        self::assertSame(
            [
                'success'    => true,
                'reassigned' => 0,
            ],
            $this->commandService(cleanupRepository: $cleanup)->reassignAndDeleteProviderAuthorization('auth-1', 'org-1', null),
        );
    }

    #[Test]
    public function reassigningMovesTheSourcesBeforeDeletingTheAuthorization(): void
    {
        $providerAuthorization = $this->oauthAuthorization('00000000-0000-0000-0000-000000000101');
        $newAuthorization      = $this->oauthAuthorization('00000000-0000-0000-0000-000000000102');
        $source                = Source::register('org-1', 'gitlab_self_hosted', 'https://gitlab.test/group/project', 'group/project', 'main');
        $this->providerAuthorizationRepository->method('findByIdInOrganization')
            ->willReturnOnConsecutiveCalls($providerAuthorization, $newAuthorization)
        ;
        $this->sourceRepository->method('findByProviderAuthorizationId')->willReturn([$source]);

        $this->sourceRepository->expects(self::once())
            ->method('save')
            ->with($source)
            ->willReturnArgument(0)
        ;
        $cleanup = $this->createMock(SourceProviderInstanceCleanupRepositoryInterface::class);
        $cleanup->expects(self::once())
            ->method('deleteAuthorization')
            ->willReturnCallback(static function(ProviderAuthorization $authorization) use ($providerAuthorization, $source): void {
                self::assertSame($providerAuthorization, $authorization);
                self::assertSame('00000000-0000-0000-0000-000000000102', $source->providerAuthorizationId());
            })
        ;

        self::assertSame(
            [
                'success'    => true,
                'reassigned' => 1,
            ],
            $this->commandService(cleanupRepository: $cleanup)->reassignAndDeleteProviderAuthorization('auth-1', 'org-1', 'auth-2'),
        );
        self::assertSame('00000000-0000-0000-0000-000000000102', $source->providerAuthorizationId());
    }

    #[Test]
    public function deleteSourceTriesTheWebhookOnceAndReportsItWhenItStays(): void
    {
        $source = Source::register(
            organizationId: 'org-1',
            provider: 'codeberg',
            canonicalUrl: 'https://codeberg.org/sirix/package',
            displayName: 'sirix/package',
            defaultRef: 'main',
            providerConfig: [
                'owner'               => 'sirix',
                'repository'          => 'package',
                'webhook_external_id' => '42',
            ],
        );
        $sourceId = '00000000-0000-0000-0000-000000000201';
        $source->setIdentifier(Uuid::fromString($sourceId));

        $registrar = $this->createMock(WebhookRegistrarInterface::class);
        $registrar->expects(self::once())->method('deregister')->with($source)->willReturn(WebhookDeregistrationOutcome::Temporary);
        $registry = $this->createStub(WebhookRegistrarRegistryInterface::class);
        $registry->method('hasProvider')->willReturn(true);
        $registry->method('forProvider')->willReturn($registrar);

        $this->sourceRepository->method('findById')->willReturn($source);
        $this->sourceRepository->expects(self::once())->method('transactionally')->willReturnCallback(static fn (callable $callback): mixed => $callback());
        $this->sourceRepository->expects(self::once())->method('deleteAndFlush')->with($source);
        $auditRecorder = $this->createMock(AuditRecorderPort::class);
        $auditRecorder->expects(self::once())->method('recordOnce')->with(
            'source-webhook-left:' . $sourceId,
            'source.webhook.left_at_provider',
            [
                'provider'        => 'codeberg',
                'repository_url'  => 'https://codeberg.org/sirix/package',
                'webhook_id'      => '42',
                'reason'          => 'temporary',
                'deletion_run_id' => '',
            ],
            'org-1',
            $sourceId,
        );

        self::assertTrue($this->commandService(
            webhookAutoRegistrationService: new WebhookAutoRegistrationService($registry, $this->sourceRepository, $this->inertSourceAuthorizationInvalidationService()),
            auditRecorderPort: $auditRecorder,
        )->deleteSource($sourceId));
    }

    private function commandService(
        ?SourceProviderInstanceRepositoryInterface $sourceProviderInstanceRepository = null,
        ?WebhookAutoRegistrationService $webhookAutoRegistrationService = null,
        ?SourceProviderInstanceCleanupRepositoryInterface $cleanupRepository = null,
        ?AuditRecorderPort $auditRecorderPort = null,
    ): SourceCommandService {
        return new SourceCommandService(
            $this->sourceRepository,
            $this->providerAuthorizationRepository,
            $this->createMock(SourceProviderRegistryInterface::class),
            new ProviderAuthorizationFactory(new ProviderAuthorizationSecrets($this->secretEncryptor)),
            new ProviderAuthorizationSecrets($this->secretEncryptor),
            new SourceAuthorizationStrategyResolver(),
            new SourceMaintenanceService($this->sourceRepository),
            $this->sourceOAuthAccountOwnershipVerifier,
            $sourceProviderInstanceRepository ?? $this->createMock(SourceProviderInstanceRepositoryInterface::class),
            $this->inertSourceAuthorizationInvalidationService(),
            $webhookAutoRegistrationService ?? $this->inertWebhookAutoRegistrationService(),
            new SourceWebhookSecrets(new SodiumSecretEncryptor('test-webhook-key')),
            new SourceProviderMetadataCatalog(),
            $cleanupRepository ?? $this->createStub(SourceProviderInstanceCleanupRepositoryInterface::class),
            $auditRecorderPort ?? $this->createStub(AuditRecorderPort::class),
        );
    }

    private function oauthAuthorization(string $id): ProviderAuthorization
    {
        $providerAuthorization = ProviderAuthorization::authorizeFromOAuth('org-1', 'gitlab_self_hosted', 'soa-1', 'oauth2', [
            'token' => 'enc_token',
        ]);
        $providerAuthorization->setIdentifier(Uuid::fromString($id));

        return $providerAuthorization;
    }

    private function providerInstance(string $providerType, string $baseUrl, string $providerInstanceId): SourceProviderInstance
    {
        $sourceProviderInstance = SourceProviderInstance::create(
            organizationId: 'org-1',
            providerType: $providerType,
            label: 'Company instance',
            baseUrl: $baseUrl,
            clientId: 'client-id',
            clientSecret: null,
            authMode: SourceProviderInstance::AUTH_MODE_OAUTH2_AND_TOKEN,
            createdByUserId: 'user-1',
        );
        $sourceProviderInstance->setIdentifier(Uuid::fromString($providerInstanceId));

        return $sourceProviderInstance;
    }
}
