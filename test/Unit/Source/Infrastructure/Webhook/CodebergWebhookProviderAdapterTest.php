<?php

declare(strict_types=1);

namespace PackioTest\Unit\Source\Infrastructure\Webhook;

use Common\Branding\BrandingConfig;
use Packio\Source\Domain\Entity\Source;
use Packio\Source\Infrastructure\Webhook\CodebergWebhookProviderAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CodebergWebhookProviderAdapter::class)]
final class CodebergWebhookProviderAdapterTest extends TestCase
{
    public function testCodebergDefaultsIgnoreProviderConfigBaseUrl(): void
    {
        $adapter = new CodebergWebhookProviderAdapter(new BrandingConfig([]));
        $source  = $this->source('codeberg', [
            'base_url' => 'https://evil.test',
        ]);

        self::assertSame('https://codeberg.org/api/v1/repos/o/r/hooks', $adapter->hooksUrl($source));
        self::assertSame('forgejo', $adapter->createPayload($source, 'https://app/hook', 's')['type']);
    }

    public function testGiteaCloudUsesConfiguredBaseUrlAndHookType(): void
    {
        $adapter = new CodebergWebhookProviderAdapter(new BrandingConfig([]), 'gitea', 'Gitea', 'gitea', 'https://gitea.com');
        $source  = $this->source('gitea', [
            'base_url' => 'https://evil.test',
        ]);

        self::assertSame('https://gitea.com/api/v1/repos/o/r/hooks', $adapter->hooksUrl($source));
        self::assertSame('gitea', $adapter->createPayload($source, 'https://app/hook', 's')['type']);
    }

    public function testSelfHostedRequiresProviderConfigBaseUrl(): void
    {
        $adapter = new CodebergWebhookProviderAdapter(new BrandingConfig([]), 'gitea_self_hosted', 'Gitea', 'gitea');

        self::assertFalse($adapter->canDeregister($this->source('gitea_self_hosted', [])));
        self::assertSame('https://git.test/api/v1/repos/o/r/hooks', $adapter->hooksUrl($this->source('gitea_self_hosted', [
            'base_url' => 'https://git.test/',
        ])));
    }

    /** @param array<string, string> $config */
    private function source(string $provider, array $config): Source
    {
        return Source::register(
            'org-1',
            $provider,
            'https://x.test/o/r',
            'o/r',
            'main',
            'public',
            null,
            null,
            [
                'owner'          => 'o',
                'repository'     => 'r',
                'webhook_secret' => 's',
                ...$config,
            ],
        );
    }
}
