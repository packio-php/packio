<?php

declare(strict_types=1);

namespace PackioTest\Unit\Source\Infrastructure\Provider;

use InvalidArgumentException;
use Packio\Source\Domain\Dto\SourceRegistrationData;
use Packio\Source\Domain\Entity\ProviderAuthorization;
use Packio\Source\Infrastructure\CodebergRepositoryUrlParser;
use Packio\Source\Infrastructure\Provider\Codeberg\CodebergProviderResourceFetcherInterface;
use Packio\Source\Infrastructure\Provider\Codeberg\CodebergSourceProvider;
use Packio\Source\Infrastructure\Provider\SourceRegistrationFactory;
use Packio\Source\Infrastructure\Provider\WebhookSecretGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CodebergSourceProvider::class)]
final class CodebergSourceProviderTest extends TestCase
{
    public function testDefaultsKeepCodebergBehaviour(): void
    {
        $fetcher = $this->createMock(CodebergProviderResourceFetcherInterface::class);
        $fetcher->expects(self::once())->method('fetchResources')->with('tok', 'https://codeberg.org', 'codeberg')->willReturn([]);
        $provider = $this->provider($fetcher);

        self::assertSame('codeberg', $provider->descriptor()->name);
        self::assertSame('Codeberg', $provider->descriptor()->label);
        $provider->resources($this->authorization('codeberg'), 'tok');

        $source = $provider->registerSource('org-1', $this->registration('codeberg', 'https://codeberg.org/o/r'));
        self::assertSame('codeberg', $source->provider());
        self::assertSame('https://codeberg.org', $source->providerConfig()['base_url'] ?? null);
    }

    public function testGiteaInstanceUsesGiteaBaseUrl(): void
    {
        $fetcher = $this->createMock(CodebergProviderResourceFetcherInterface::class);
        $fetcher->expects(self::once())->method('fetchResources')->with('tok', 'https://gitea.com', 'gitea')->willReturn([]);
        $provider = $this->provider($fetcher, 'gitea', 'Gitea', 'https://gitea.com');

        self::assertSame('gitea', $provider->descriptor()->name);
        self::assertSame('Gitea', $provider->descriptor()->label);
        $provider->resources($this->authorization('gitea'), 'tok');

        $source = $provider->registerSource('org-1', $this->registration('gitea', 'https://gitea.com/o/r.git'));
        self::assertSame('gitea', $source->provider());
        self::assertSame('https://gitea.com/o/r', $source->canonicalUrl());
        self::assertSame('https://gitea.com', $source->providerConfig()['base_url'] ?? null);

        $this->expectException(InvalidArgumentException::class);
        $provider->registerSource('org-1', $this->registration('gitea', 'https://codeberg.org/o/r'));
    }

    private function provider(
        CodebergProviderResourceFetcherInterface $fetcher,
        string $key = 'codeberg',
        string $label = 'Codeberg',
        string $baseUrl = 'https://codeberg.org',
    ): CodebergSourceProvider {
        return new CodebergSourceProvider(
            new CodebergRepositoryUrlParser(),
            $fetcher,
            new SourceRegistrationFactory(),
            new WebhookSecretGenerator(),
            $key,
            $label,
            $baseUrl,
        );
    }

    private function authorization(string $provider): ProviderAuthorization
    {
        return ProviderAuthorization::authorize(organizationId: 'org-1', provider: $provider, authStrategy: 'token', configuration: []);
    }

    private function registration(string $provider, string $url): SourceRegistrationData
    {
        return new SourceRegistrationData(
            provider: $provider,
            organizationId: 'org-1',
            resourceId: $url,
            name: 'o/r',
            type: $provider,
            url: $url,
            defaultBranch: 'main',
            visibility: 'public',
        );
    }
}
