<?php

declare(strict_types=1);

namespace PackioTest\Unit\Source\Infrastructure\Provider;

use InvalidArgumentException;
use Packio\Source\Domain\Dto\SourceRegistrationData;
use Packio\Source\Domain\Entity\ProviderAuthorization;
use Packio\Source\Infrastructure\CodebergRepositoryUrlParser;
use Packio\Source\Infrastructure\Provider\Codeberg\CodebergProviderResourceFetcherInterface;
use Packio\Source\Infrastructure\Provider\ForgejoSelfHosted\ForgejoSelfHostedSourceProvider;
use Packio\Source\Infrastructure\Provider\ProviderResourceFallbackFactory;
use Packio\Source\Infrastructure\Provider\SourceRegistrationFactory;
use Packio\Source\Infrastructure\Provider\WebhookSecretGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

#[CoversClass(ForgejoSelfHostedSourceProvider::class)]
final class GiteaSelfHostedSourceProviderTest extends TestCase
{
    public function testDescriptor(): void
    {
        $providerDescriptor = $this->provider()->descriptor();

        self::assertSame('gitea_self_hosted', $providerDescriptor->name);
        self::assertSame('Gitea Self-Hosted', $providerDescriptor->label);
        self::assertSame(['oauth2', 'token'], $providerDescriptor->authorizationStrategies);
    }

    public function testResourcesFetchesFromInstanceBaseUrl(): void
    {
        $fetcher = $this->createMock(CodebergProviderResourceFetcherInterface::class);
        $fetcher->expects(self::once())
            ->method('fetchResources')
            ->with('token', 'https://gitea.company.test/git', 'gitea_self_hosted')
            ->willReturn([])
        ;

        $this->provider($fetcher)->resources($this->authorization(), 'token');
    }

    public function testRegisterSourceRejectsRepositoryFromDifferentProviderInstance(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Gitea repository URL does not match the selected provider instance');

        $this->provider()->registerSource('org-1', $this->registration('https://other-gitea.company.test/team/package'), $this->authorization());
    }

    public function testRegisterSourceStoresMatchingProviderInstance(): void
    {
        $source = $this->provider()->registerSource(
            'org-1',
            $this->registration('https://gitea.company.test/git/team/package.git'),
            $this->authorization(),
        );

        self::assertSame('gitea_self_hosted', $source->provider());
        self::assertSame('https://gitea.company.test/git/team/package', $source->canonicalUrl());
        self::assertSame('instance-1', $source->providerInstanceId());
        $providerConfig = $source->providerConfig();
        self::assertSame('team', $providerConfig['owner'] ?? null);
        self::assertSame('package', $providerConfig['repository'] ?? null);
        self::assertSame('https://gitea.company.test/git', $providerConfig['base_url'] ?? null);
        self::assertSame('instance-1', $providerConfig['provider_instance_id'] ?? null);
        self::assertNotSame('', $providerConfig['webhook_secret'] ?? '');
    }

    private function authorization(): ProviderAuthorization
    {
        $providerAuthorization = ProviderAuthorization::authorize(
            organizationId: 'org-1',
            provider: 'gitea_self_hosted',
            authStrategy: 'token',
            configuration: [
                'base_url' => 'https://gitea.company.test/git',
            ],
        );
        $providerAuthorization->assignProviderInstance('instance-1');
        $providerAuthorization->setIdentifier(Uuid::fromString('00000000-0000-0000-0000-000000000001'));

        return $providerAuthorization;
    }

    private function registration(string $url): SourceRegistrationData
    {
        return new SourceRegistrationData(
            provider: 'gitea_self_hosted',
            organizationId: 'org-1',
            resourceId: $url,
            name: 'team/package',
            type: 'gitea_self_hosted',
            url: $url,
            defaultBranch: 'main',
            visibility: 'private',
        );
    }

    private function provider(
        ?CodebergProviderResourceFetcherInterface $codebergProviderResourceFetcher = null
    ): ForgejoSelfHostedSourceProvider {
        return new ForgejoSelfHostedSourceProvider(
            new CodebergRepositoryUrlParser(),
            $codebergProviderResourceFetcher ?? $this->createStub(CodebergProviderResourceFetcherInterface::class),
            new ProviderResourceFallbackFactory(),
            new SourceRegistrationFactory(),
            new WebhookSecretGenerator(),
            'gitea_self_hosted',
            'Gitea',
        );
    }
}
