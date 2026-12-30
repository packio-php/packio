<?php

declare(strict_types=1);

namespace PackioTest\Unit\Release\Application\Service;

use Packio\Release\Application\Service\SourceBranchReleasePruner;
use Packio\Release\Domain\Entity\Release;
use Packio\Release\Domain\Repository\ReleaseRepositoryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sirix\Cycle\Extension\Domain\Contract\EntityInterface;

#[CoversClass(SourceBranchReleasePruner::class)]
final class SourceBranchReleasePrunerTest extends TestCase
{
    #[Test]
    public function deletedBranchIsPrunedWithArchiveKey(): void
    {
        $release = $this->release('2015.8', 'branch', '2015.8', distData: [
            'storage' => [
                'key' => 'a/b.zip',
            ],
        ]);
        $repo    = new PrunerRepositoryStub([$release]);

        $result = $this->prune($repo, published: ['dev-main'], branches: ['main']);

        self::assertSame(
            [[
                'version'     => '2015.8',
                'reference'   => '2015.8',
                'reason'      => 'reference_deleted',
                'storage_key' => 'a/b.zip',
            ]],
            $result,
        );
        self::assertSame([$release], $repo->deleted);
    }

    #[Test]
    public function changedVersionOfExistingBranchGetsVersionChangedReason(): void
    {
        $release = $this->release('2015.8', 'branch', '2015.8');

        $result = $this->prune(new PrunerRepositoryStub([$release]), published: ['2015.8.x-dev'], branches: ['2015.8']);

        self::assertSame('version_changed', $result[0]['reason']);
        self::assertSame('', $result[0]['storage_key']);
    }

    #[Test]
    public function tagReleaseWithBranchLikeNameIsKept(): void
    {
        $tag  = $this->release('2015.8', 'tag', '2015.8');
        $repo = new PrunerRepositoryStub([$tag]);

        self::assertSame([], $this->prune($repo, published: ['2015.8.x-dev'], branches: ['2015.8']));
        self::assertSame([], $repo->deleted);
    }

    #[Test]
    public function inactiveBranchReleaseIsPruned(): void
    {
        $release = $this->release('dev-old', 'branch', 'old', active: false);

        self::assertCount(1, $this->prune(new PrunerRepositoryStub([$release])));
    }

    #[Test]
    public function keptReleasesAreNotDeleted(): void
    {
        $skipped    = $this->release('dev-skipped', 'branch', 'skipped');
        $published  = $this->release('dev-main', 'branch', 'main');
        $tag        = $this->release('1.0.0', 'tag', 'v1.0.0');
        $noType     = $this->release('0.9.0', null, 'v0.9.0');
        $noRef      = $this->release('dev-x', 'branch', '');
        $otherSrc   = $this->release('dev-other', 'branch', 'other', sourceId: 'source-2');
        $all        = [$skipped, $published, $tag, $noType, $noRef, $otherSrc];
        $repo       = new PrunerRepositoryStub($all);

        $result = $this->prune($repo, published: ['dev-main'], skipped: ['skipped']);

        self::assertSame([], $result);
        self::assertSame([], $repo->deleted);
    }

    #[Test]
    public function emptySourceIdDeletesNothing(): void
    {
        $release = $this->release('dev-old', 'branch', 'old');
        $repo    = new PrunerRepositoryStub([$release]);

        self::assertSame([], new SourceBranchReleasePruner($repo)->pruneForSourcePackage('org-1', ' ', 'vendor/package', [], [], []));
        self::assertSame([], $repo->deleted);
    }

    /**
     * @param list<string> $published
     * @param list<string> $branches
     * @param list<string> $skipped
     *
     * @return list<array{version: string, reference: string, reason: string, storage_key: string}>
     */
    private function prune(
        PrunerRepositoryStub $repo,
        array $published = [],
        array $branches = [],
        array $skipped = [],
    ): array {
        return new SourceBranchReleasePruner($repo)
            ->pruneForSourcePackage('org-1', 'source-1', 'vendor/package', $published, $branches, $skipped)
        ;
    }

    /**
     * @param array<string, mixed> $distData
     */
    private function release(
        string $version,
        ?string $type,
        string $reference,
        bool $active = true,
        string $sourceId = 'source-1',
        array $distData = [],
    ): Release {
        return new Release(
            organizationId: 'org-1',
            packageName: 'vendor/package',
            version: $version,
            reference: $version,
            active: $active,
            sourceData: [
                'source_id' => $sourceId,
            ],
            distData: $distData,
            upstreamReference: $reference,
            referenceType: $type,
        );
    }
}

final class PrunerRepositoryStub implements ReleaseRepositoryInterface
{
    /** @var list<EntityInterface> */
    public array $deleted = [];

    /**
     * @param list<Release> $releases
     */
    public function __construct(private readonly array $releases) {}

    public function save(Release $release): Release
    {
        return $release;
    }

    public function incrementDownloadCount(string $organizationId, string $packageName, string $version): bool
    {
        return false;
    }

    public function upsertByNaturalKey(Release $release): Release
    {
        return $release;
    }

    public function updateDistStorageMetadataByNaturalKey(
        string $organizationId,
        string $packageName,
        string $version,
        string $expectedReference,
        array $storageData,
    ): ?Release {
        return null;
    }

    public function deleteAndFlush(EntityInterface $entity, bool $cascade = true): void
    {
        $this->deleted[] = $entity;
    }

    public function findByPackageAndVersion(string $packageName, string $version, string $organizationId): ?Release
    {
        return null;
    }

    public function archiveReferencesForPackages(array $packageNames, string $organizationId): array
    {
        return [];
    }

    public function findPackageKeys(): array
    {
        return [];
    }

    public function findActiveVersionsByOrganization(string $organizationId): array
    {
        return [];
    }

    public function findByPackageName(string $packageName, string $organizationId): array
    {
        return $this->releases;
    }
}
