<?php

declare(strict_types=1);

namespace PackioTest\Integration\Publication\Infrastructure\Synchronizer;

use DateTimeImmutable;
use Packio\Publication\Application\Port\SynchronizerDependenciesPort;
use Packio\Publication\Application\Service\ComposerVersionResolver;
use Packio\Publication\Application\Service\PackageReadmeSyncService;
use Packio\Publication\Infrastructure\Codeberg\CodebergAccessCredentials;
use Packio\Publication\Infrastructure\Codeberg\CodebergComposerMetadataFetcherInterface;
use Packio\Publication\Infrastructure\Codeberg\CodebergPackageMetadata;
use Packio\Publication\Infrastructure\Codeberg\CodebergRepositorySnapshot;
use Packio\Publication\Infrastructure\Composer\ComposerReleaseDateMap;
use Packio\Publication\Infrastructure\Composer\ComposerReleaseDateProviderInterface;
use Packio\Publication\Infrastructure\Readme\CodebergPackageReadmeExtractorInterface;
use Packio\Publication\Infrastructure\Synchronizer\CodebergPublicationAdapter;
use Packio\Publication\Infrastructure\Synchronizer\ProviderPublicationSynchronizer;
use Packio\Publication\Infrastructure\Synchronizer\ProviderSourcePublicationSynchronizer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ProviderPublicationSynchronizer::class)]
#[CoversClass(ProviderSourcePublicationSynchronizer::class)]
#[CoversClass(CodebergPublicationAdapter::class)]
final class GiteaSelfHostedProviderPublicationSynchronizerTest extends TestCase
{
    private const string SOURCE_ID    = 'source-07';
    private const string ORG_ID       = 'org-01';
    private const string OWNER        = 'vendor';
    private const string REPO         = 'package';
    private const string PACKAGE_NAME = 'vendor/package';
    private const string BASE_URL     = 'https://gitea.company.test/git';

    public function testSynchronizeTalksToInstanceAndPublishesInstanceUrls(): void
    {
        $source = $this->source([
            'base_url' => self::BASE_URL,
        ]);

        $syncPort        = $this->createStub(SynchronizerDependenciesPort::class);
        $fetcher         = $this->createMock(CodebergComposerMetadataFetcherInterface::class);
        $readmeExtractor = $this->createStub(CodebergPackageReadmeExtractorInterface::class);
        $releaseDates    = $this->createStub(ComposerReleaseDateProviderInterface::class);

        $syncPort->method('resolveSourceAuthorizationSecret')->willReturn('gitea-token');
        $syncPort->method('findPackageInOrganization')->willReturn(null);
        $syncPort->method('markSyncSucceeded')->willReturn($source);
        $releaseDates->method('resolve')->willReturn(new ComposerReleaseDateMap([], new DateTimeImmutable('2024-05-06T12:00:00+00:00')));

        // The HTTP fetcher builds {baseUrl}/api/v1/... from these credentials.
        $giteaCredentials = self::callback(static fn (CodebergAccessCredentials $credentials): bool => self::BASE_URL === $credentials->baseUrl && 'gitea-token' === $credentials->token);
        $fetcher->expects(self::once())->method('snapshot')->with(self::OWNER, self::REPO, $giteaCredentials)
            ->willReturn(new CodebergRepositorySnapshot(defaultBranch: 'main', tags: []))
        ;
        $fetcher->expects(self::once())->method('fetchReference')->with(self::OWNER, self::REPO, self::anything(), 'main', $giteaCredentials)
            ->willReturn(new CodebergPackageMetadata(
                owner: self::OWNER,
                repository: self::REPO,
                reference: 'main',
                composer: [
                    'name' => self::PACKAGE_NAME,
                ],
                defaultBranch: 'main',
                baseUrl: self::BASE_URL,
            ))
        ;

        $upserted  = null;
        $published = null;
        $syncPort->method('upsertPackage')->willReturnCallback(static function(array $data) use (&$upserted): array {
            $upserted = $data;

            return $data + [
                'name'           => self::PACKAGE_NAME,
                'organizationId' => self::ORG_ID,
            ];
        });
        $syncPort->method('publishRelease')->willReturnCallback(static function(array $data) use (&$published): array {
            $published = $data;

            return $data;
        });

        $this->synchronizer($syncPort, $fetcher, $readmeExtractor, $releaseDates)->synchronize($source);

        self::assertIsArray($upserted);
        self::assertSame('gitea_self_hosted', $upserted['sourceType']);
        self::assertSame('https://gitea.company.test/git/vendor/package', $upserted['sourceUrl']);
        self::assertIsArray($published);
        self::assertSame('https://gitea.company.test/git/vendor/package.git', $published['source']['url']);
        self::assertStringStartsWith('https://gitea.company.test/git/vendor/package/archive/', $published['dist']['url']);
    }

    public function testSynchronizeRefusesSourceWithoutBaseUrl(): void
    {
        $syncPort = $this->createStub(SynchronizerDependenciesPort::class);
        $syncPort->method('resolveSourceAuthorizationSecret')->willReturn('gitea-token');

        // No fallback host: neither gitea.com nor codeberg.org may be queried.
        $fetcher = $this->createMock(CodebergComposerMetadataFetcherInterface::class);
        $fetcher->expects(self::never())->method('snapshot');
        $fetcher->expects(self::never())->method('fetchReference');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Source is missing base_url in providerConfig.');

        $this->synchronizer(
            $syncPort,
            $fetcher,
            $this->createStub(CodebergPackageReadmeExtractorInterface::class),
            $this->createStub(ComposerReleaseDateProviderInterface::class),
        )->synchronize($this->source([]));
    }

    /**
     * @param array<string, mixed> $providerConfig
     *
     * @return array<string, mixed>
     */
    private function source(array $providerConfig): array
    {
        return [
            'id'             => self::SOURCE_ID,
            'owner'          => self::OWNER,
            'repository'     => self::REPO,
            'organizationId' => self::ORG_ID,
            'visibility'     => 'public',
            'providerConfig' => $providerConfig,
            'url'            => self::BASE_URL . '/' . self::OWNER . '/' . self::REPO,
        ];
    }

    private function synchronizer(
        SynchronizerDependenciesPort $syncPort,
        CodebergComposerMetadataFetcherInterface $fetcher,
        CodebergPackageReadmeExtractorInterface $readmeExtractor,
        ComposerReleaseDateProviderInterface $releaseDates,
    ): ProviderSourcePublicationSynchronizer {
        return new ProviderSourcePublicationSynchronizer(
            new ProviderPublicationSynchronizer($syncPort, new ComposerVersionResolver(), $releaseDates),
            new CodebergPublicationAdapter($fetcher, $readmeExtractor, new PackageReadmeSyncService($syncPort), 'gitea_self_hosted'),
        );
    }
}
