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
use Packio\Publication\Infrastructure\Git\GitReference;
use Packio\Publication\Infrastructure\Readme\CodebergPackageReadmeExtractorInterface;
use Packio\Publication\Infrastructure\Synchronizer\CodebergPublicationAdapter;
use Packio\Publication\Infrastructure\Synchronizer\ProviderPublicationSynchronizer;
use Packio\Publication\Infrastructure\Synchronizer\ProviderSourcePublicationSynchronizer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ProviderPublicationSynchronizer::class)]
#[CoversClass(ProviderSourcePublicationSynchronizer::class)]
#[AllowMockObjectsWithoutExpectations]
final class ForgejoSelfHostedProviderPublicationSynchronizerTest extends TestCase
{
    private const string SOURCE_ID      = 'source-06';
    private const string ORG_ID         = 'org-01';
    private const string OWNER          = 'vendor';
    private const string REPO           = 'readme-package';
    private const string PACKAGE_NAME   = 'vendor/readme-package';
    private const string DEFAULT_BRANCH = 'main';
    private const string BASE_URL       = 'https://forgejo.company.test';
    private const string README_HTML    = '<p>Package README</p>';

    public function testSynchronizeUpdatesPackageReadmeWhenExtractorIsPresent(): void
    {
        $source = [
            'id'             => self::SOURCE_ID,
            'owner'          => self::OWNER,
            'repository'     => self::REPO,
            'organizationId' => self::ORG_ID,
            'visibility'     => 'public',
            'providerConfig' => [
                'base_url' => self::BASE_URL,
            ],
            'url'            => self::BASE_URL . '/' . self::OWNER . '/' . self::REPO,
        ];

        $codebergRepositorySnapshot = new CodebergRepositorySnapshot(
            defaultBranch: self::DEFAULT_BRANCH,
            tags: [],
        );

        $codebergPackageMetadata = new CodebergPackageMetadata(
            owner: self::OWNER,
            repository: self::REPO,
            reference: self::DEFAULT_BRANCH,
            composer: [
                'name'        => self::PACKAGE_NAME,
                'description' => 'Test package with README',
            ],
            defaultBranch: self::DEFAULT_BRANCH,
            baseUrl: self::BASE_URL,
        );

        $upsertedPackage = [
            'name'           => self::PACKAGE_NAME,
            'type'           => 'library',
            'description'    => 'Test package with README',
            'visibility'     => 'public',
            'sourceType'     => 'forgejo_self_hosted',
            'sourceUrl'      => self::BASE_URL . '/' . self::OWNER . '/' . self::REPO,
            'createdAt'      => '2025-01-01T00:00:00+00:00',
            'updatedAt'      => '2025-01-01T00:00:00+00:00',
            'organizationId' => self::ORG_ID,
            'sourceId'       => self::SOURCE_ID,
        ];

        $syncPort        = $this->createMock(SynchronizerDependenciesPort::class);
        $fetcher         = $this->createMock(CodebergComposerMetadataFetcherInterface::class);
        $readmeExtractor = $this->createMock(CodebergPackageReadmeExtractorInterface::class);
        $releaseDates    = $this->createMock(ComposerReleaseDateProviderInterface::class);

        $syncPort
            ->expects(self::once())
            ->method('resolveSourceAuthorizationSecret')
            ->with(self::SOURCE_ID)
            ->willReturn('test-token')
        ;

        $fetcher
            ->expects(self::once())
            ->method('snapshot')
            ->with(self::OWNER, self::REPO, self::isInstanceOf(CodebergAccessCredentials::class))
            ->willReturn($codebergRepositorySnapshot)
        ;

        $fetcher
            ->expects(self::once())
            ->method('fetchReference')
            ->with(self::OWNER, self::REPO, new GitReference(self::DEFAULT_BRANCH, self::DEFAULT_BRANCH, GitReference::TYPE_BRANCH), self::DEFAULT_BRANCH, self::isInstanceOf(CodebergAccessCredentials::class))
            ->willReturn($codebergPackageMetadata)
        ;

        $releaseDates
            ->expects(self::once())
            ->method('resolve')
            ->with($source, 'test-token', self::isString())
            ->willReturn(new ComposerReleaseDateMap(
                [
                    self::DEFAULT_BRANCH => '2024-05-06T12:00:00+00:00',
                ],
                new DateTimeImmutable('2024-05-06T12:00:00+00:00'),
            ))
        ;

        $syncPort
            ->expects(self::once())
            ->method('findPackageInOrganization')
            ->with(self::ORG_ID, self::PACKAGE_NAME)
            ->willReturn(null)
        ;

        $syncPort
            ->expects(self::once())
            ->method('upsertPackage')
            ->willReturnCallback(static function(array $data) use ($upsertedPackage): array {
                self::assertSame('forgejo_self_hosted', $data['sourceType']);
                self::assertSame(self::BASE_URL . '/' . self::OWNER . '/' . self::REPO, $data['sourceUrl']);

                return $upsertedPackage;
            })
        ;

        $syncPort
            ->expects(self::once())
            ->method('publishRelease')
            ->willReturnCallback(static function(array $data): array {
                self::assertSame(self::BASE_URL . '/' . self::OWNER . '/' . self::REPO . '.git', $data['source']['url']);
                self::assertSame(self::BASE_URL . '/' . self::OWNER . '/' . self::REPO . '/archive/' . self::DEFAULT_BRANCH . '.zip', $data['dist']['url']);
                self::assertSame('2024-05-06T12:00:00+00:00', $data['releasedAt'] ?? null);

                return $data;
            })
        ;

        $readmeExtractor
            ->expects(self::once())
            ->method('extractCodebergReadmeHtml')
            ->with(self::OWNER, self::REPO, self::DEFAULT_BRANCH, self::isInstanceOf(CodebergAccessCredentials::class))
            ->willReturn(self::README_HTML)
        ;

        $syncPort
            ->expects(self::once())
            ->method('updatePackageReadmeHtml')
            ->with(self::ORG_ID, self::PACKAGE_NAME, self::README_HTML)
            ->willReturn($upsertedPackage)
        ;

        $syncPort
            ->expects(self::once())
            ->method('markSyncSucceeded')
            ->with(self::SOURCE_ID)
            ->willReturn($source)
        ;

        $syncPort
            ->expects(self::once())
            ->method('recordAudit')
            ->with(
                self::stringContains('publication.forgejo_self_hosted'),
                self::isArray(),
                self::identicalTo(self::ORG_ID),
                self::identicalTo(self::SOURCE_ID),
                self::identicalTo(self::PACKAGE_NAME),
            )
        ;

        $providerSourcePublicationSynchronizer = new ProviderSourcePublicationSynchronizer(
            new ProviderPublicationSynchronizer($syncPort, new ComposerVersionResolver(), $releaseDates),
            new CodebergPublicationAdapter($fetcher, $readmeExtractor, new PackageReadmeSyncService($syncPort), 'forgejo_self_hosted'),
        );

        $publicationSyncResult = $providerSourcePublicationSynchronizer->synchronize($source);

        self::assertTrue($publicationSyncResult->created);
        self::assertSame(self::PACKAGE_NAME, $publicationSyncResult->package['name']);
    }

    public function testSynchronizePublishesNumericBranchAsDevVersionAndPrunesStaleReleases(): void
    {
        $source = [
            'id'             => self::SOURCE_ID,
            'owner'          => self::OWNER,
            'repository'     => self::REPO,
            'organizationId' => self::ORG_ID,
            'visibility'     => 'public',
            'providerConfig' => [
                'base_url' => self::BASE_URL,
            ],
            'url'            => self::BASE_URL . '/' . self::OWNER . '/' . self::REPO,
        ];

        $codebergRepositorySnapshot = new CodebergRepositorySnapshot(
            defaultBranch: self::DEFAULT_BRANCH,
            tags: [new GitReference('2015.8.1', '1111111111111111111111111111111111111111', GitReference::TYPE_TAG)],
            branches: [new GitReference('2015.8', '2222222222222222222222222222222222222222', GitReference::TYPE_BRANCH)],
        );

        $makeMetadata = static fn (string $ref, string $sha, string $type): CodebergPackageMetadata => new CodebergPackageMetadata(
            owner: self::OWNER,
            repository: self::REPO,
            reference: $ref,
            composer: [
                'name'        => self::PACKAGE_NAME,
                'description' => 'Test package with README',
            ],
            defaultBranch: self::DEFAULT_BRANCH,
            commitReference: $sha,
            refType: $type,
            baseUrl: self::BASE_URL,
        );

        $upsertedPackage = [
            'name'           => self::PACKAGE_NAME,
            'type'           => 'library',
            'description'    => 'Test package with README',
            'visibility'     => 'public',
            'sourceType'     => 'forgejo_self_hosted',
            'sourceUrl'      => self::BASE_URL . '/' . self::OWNER . '/' . self::REPO,
            'createdAt'      => '2025-01-01T00:00:00+00:00',
            'updatedAt'      => '2025-01-01T00:00:00+00:00',
            'organizationId' => self::ORG_ID,
            'sourceId'       => self::SOURCE_ID,
        ];

        $syncPort        = $this->createMock(SynchronizerDependenciesPort::class);
        $fetcher         = $this->createMock(CodebergComposerMetadataFetcherInterface::class);
        $readmeExtractor = $this->createMock(CodebergPackageReadmeExtractorInterface::class);
        $releaseDates    = $this->createMock(ComposerReleaseDateProviderInterface::class);

        $syncPort
            ->expects(self::once())
            ->method('resolveSourceAuthorizationSecret')
            ->with(self::SOURCE_ID)
            ->willReturn('test-token')
        ;

        $fetcher
            ->expects(self::once())
            ->method('snapshot')
            ->with(self::OWNER, self::REPO, self::isInstanceOf(CodebergAccessCredentials::class))
            ->willReturn($codebergRepositorySnapshot)
        ;

        $fetcher
            ->expects(self::exactly(3))
            ->method('fetchReference')
            ->willReturnCallback(static function(mixed ...$args) use ($makeMetadata): CodebergPackageMetadata {
                foreach ($args as $arg) {
                    if ($arg instanceof GitReference) {
                        return $makeMetadata($arg->name, $arg->commit, $arg->type);
                    }
                }

                throw new RuntimeException('Unexpected fetch.');
            })
        ;

        $releaseDates
            ->expects(self::once())
            ->method('resolve')
            ->with($source, 'test-token', self::isString())
            ->willReturn(new ComposerReleaseDateMap(
                [
                    self::DEFAULT_BRANCH => '2024-05-06T12:00:00+00:00',
                ],
                new DateTimeImmutable('2024-05-06T12:00:00+00:00'),
            ))
        ;

        $syncPort
            ->expects(self::once())
            ->method('findPackageInOrganization')
            ->with(self::ORG_ID, self::PACKAGE_NAME)
            ->willReturn(null)
        ;

        $syncPort
            ->expects(self::once())
            ->method('upsertPackage')
            ->willReturnCallback(static function(array $data) use ($upsertedPackage): array {
                self::assertSame('forgejo_self_hosted', $data['sourceType']);
                self::assertSame(self::BASE_URL . '/' . self::OWNER . '/' . self::REPO, $data['sourceUrl']);

                return $upsertedPackage;
            })
        ;

        $published = [];
        $syncPort
            ->expects(self::exactly(3))
            ->method('publishRelease')
            ->willReturnCallback(static function(array $data) use (&$published): array {
                $published[] = $data['version'];

                return $data;
            })
        ;

        $readmeExtractor
            ->expects(self::once())
            ->method('extractCodebergReadmeHtml')
            ->with(self::OWNER, self::REPO, self::DEFAULT_BRANCH, self::isInstanceOf(CodebergAccessCredentials::class))
            ->willReturn(self::README_HTML)
        ;

        $syncPort
            ->expects(self::once())
            ->method('updatePackageReadmeHtml')
            ->with(self::ORG_ID, self::PACKAGE_NAME, self::README_HTML)
            ->willReturn($upsertedPackage)
        ;

        $syncPort
            ->expects(self::once())
            ->method('markSyncSucceeded')
            ->with(self::SOURCE_ID)
            ->willReturn($source)
        ;

        $syncPort
            ->expects(self::once())
            ->method('recordAudit')
            ->with(
                self::stringContains('publication.forgejo_self_hosted'),
                self::isArray(),
                self::identicalTo(self::ORG_ID),
                self::identicalTo(self::SOURCE_ID),
                self::identicalTo(self::PACKAGE_NAME),
            )
        ;

        $pruneArgs = [];
        $syncPort
            ->expects(self::once())
            ->method('pruneSourceBranchReleases')
            ->willReturnCallback(static function(string $organizationId, string $sourceId, string $packageName, array $versions, array $branches) use (&$pruneArgs): array {
                $pruneArgs = [$versions, $branches];

                return [];
            })
        ;

        $providerSourcePublicationSynchronizer = new ProviderSourcePublicationSynchronizer(
            new ProviderPublicationSynchronizer($syncPort, new ComposerVersionResolver(), $releaseDates),
            new CodebergPublicationAdapter($fetcher, $readmeExtractor, new PackageReadmeSyncService($syncPort), 'forgejo_self_hosted'),
        );

        $providerSourcePublicationSynchronizer->synchronize($source);

        self::assertEqualsCanonicalizing(['2015.8.1', '2015.8.x-dev', 'dev-main'], $published);
        self::assertEqualsCanonicalizing(['2015.8.1', '2015.8.x-dev', 'dev-main'], $pruneArgs[0]);
        self::assertContains('2015.8', $pruneArgs[1]);
    }
}
