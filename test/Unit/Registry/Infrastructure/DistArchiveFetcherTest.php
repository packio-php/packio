<?php

declare(strict_types=1);

namespace PackioTest\Unit\Registry\Infrastructure;

use Common\Branding\BrandingConfig;
use Common\Infrastructure\HttpClient\UpstreamHttpClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Packio\Registry\Infrastructure\BitbucketDistArchiveFetcher;
use Packio\Registry\Infrastructure\CodebergDistArchiveFetcher;
use Packio\Registry\Infrastructure\DistArchiveFetcher;
use Packio\Registry\Infrastructure\GenericGitDistArchiveFetcher;
use Packio\Registry\Infrastructure\GitlabDistArchiveFetcher;
use Packio\Registry\Infrastructure\GitlabSelfHostedDistArchiveFetcher;
use Packio\Registry\Infrastructure\HttpDistArchiveDownloader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

#[CoversClass(DistArchiveFetcher::class)]
final class DistArchiveFetcherTest extends TestCase
{
    #[Test]
    public function forgejoSelfHostedDownloadsFromInstanceBaseUrl(): void
    {
        $urls = $this->fetchUrls('forgejo_self_hosted', 'https://forgejo.example.test');

        self::assertSame(['https://forgejo.example.test/api/v1/repos/vendor/package/archive/v1.0.0.zip'], $urls);
    }

    #[Test]
    public function forgejoSelfHostedRejectsEmptyBaseUrl(): void
    {
        $this->expectException(RuntimeException::class);

        $this->fetchUrls('forgejo_self_hosted', ' ');
    }

    #[Test]
    public function giteaDownloadsFromSourceBaseUrl(): void
    {
        $urls = $this->fetchUrls('gitea', 'https://gitea.com');

        self::assertSame(['https://gitea.com/api/v1/repos/vendor/package/archive/v1.0.0.zip'], $urls);
    }

    #[Test]
    public function giteaRejectsEmptyBaseUrl(): void
    {
        $this->expectException(RuntimeException::class);

        $this->fetchUrls('gitea', '');
    }

    #[Test]
    public function giteaSelfHostedDownloadsFromInstanceBaseUrl(): void
    {
        $urls = $this->fetchUrls('gitea_self_hosted', 'https://gitea.example.test/git');

        self::assertSame(['https://gitea.example.test/git/api/v1/repos/vendor/package/archive/v1.0.0.zip'], $urls);
    }

    #[Test]
    public function giteaSelfHostedRejectsEmptyBaseUrl(): void
    {
        $this->expectException(RuntimeException::class);

        $this->fetchUrls('gitea_self_hosted', ' ');
    }

    #[Test]
    public function codebergIgnoresBaseUrlAndStaysOnCodebergOrg(): void
    {
        $urls = $this->fetchUrls('codeberg', 'https://evil.example.test');

        self::assertSame(['https://codeberg.org/api/v1/repos/vendor/package/archive/v1.0.0.zip'], $urls);
    }

    /**
     * @return list<string>
     */
    private function fetchUrls(string $provider, string $baseUrl): array
    {
        $urls         = [];
        $handlerStack = HandlerStack::create(new MockHandler([new Response(200, [], 'zip')]));
        $handlerStack->push(Middleware::tap(static function(RequestInterface $request) use (&$urls): void {
            $urls[] = (string) $request->getUri();
        }));

        $brandingConfig = new BrandingConfig([
            'http_user_agent' => 'Packio/Tests',
        ]);
        $downloader     = new HttpDistArchiveDownloader(new UpstreamHttpClient(new Client([
            'handler' => $handlerStack,
        ])));
        $genericGit     = new GenericGitDistArchiveFetcher();

        new DistArchiveFetcher(
            $brandingConfig,
            new GitlabDistArchiveFetcher($genericGit),
            new GitlabSelfHostedDistArchiveFetcher($brandingConfig, $downloader),
            new BitbucketDistArchiveFetcher($genericGit),
            new CodebergDistArchiveFetcher($brandingConfig, $downloader),
            $genericGit,
            $downloader,
        )->fetchArchive($provider, 'vendor', 'package', 'v1.0.0', 'token', $baseUrl);

        return $urls;
    }
}
