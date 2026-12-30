<?php

declare(strict_types=1);

namespace PackioTest\Integration\Release\Infrastructure\Facade;

use Cycle\Database\DatabaseInterface;
use Cycle\ORM\ORMInterface;
use JsonException;
use Packio\Release\Api\ReleaseApiFacadeInterface;
use Packio\Release\Domain\Entity\Release;
use Packio\Release\Domain\Repository\ReleaseRepositoryInterface;
use PackioTest\Support\Base\IntegrationTestCase;
use PackioTest\Support\Builder\ReleaseBuilder;
use PHPUnit\Framework\Attributes\Test;
use Traversable;

use function array_column;
use function array_map;
use function iterator_count;
use function json_encode;
use function usort;

final class ReleaseArchiveReferencesTest extends IntegrationTestCase
{
    private const string ORG_A = 'org-refs-a';
    private const string ORG_B = 'org-refs-b';

    #[Test]
    public function returnsEveryVersionWithItsRecordedStorageKey(): void
    {
        $this->publish('vendor/one', '1.0.0', [
            'storage' => [
                'key' => 'some/key.zip',
            ],
        ]);
        $this->publish('vendor/one', '2.0.0', [
            'storage' => 'garbage',
        ]);
        $this->publish('vendor/one', '3.0.0', [
            'storage' => [
                'key' => ['nested'],
            ],
        ]);
        $this->publish('vendor/one', '4.0.0', []);
        $this->publish('vendor/two', '5.0.0', []);
        $this->publish('vendor/one', '6.0.0', [], self::ORG_B);
        $this->deactivate('vendor/one', '1.0.0');

        $references = $this->facade()->archiveReferencesForPackages(['vendor/one'], self::ORG_A);
        usort($references, static fn (array $left, array $right): int => $left['version'] <=> $right['version']);

        self::assertSame(['1.0.0', '2.0.0', '3.0.0', '4.0.0'], array_column($references, 'version'));
        self::assertSame(['some/key.zip', null, null, null], array_column($references, 'storage_key'));
        self::assertSame('ref-1.0.0', $references[0]['reference']);
    }

    #[Test]
    public function matchesPackageNameIgnoringCaseAndSurroundingWhitespace(): void
    {
        $this->publish('Acme/Tool', '1.0.0', []);
        $this->publish(" acme/tool\n", '2.0.0', []);

        self::assertCount(2, $this->facade()->archiveReferencesForPackages(['acme/tool'], self::ORG_A));
        self::assertCount(2, $this->facade()->archiveReferencesForPackages(['ACME/TOOL'], self::ORG_A));
    }

    #[Test]
    public function returnsSeveralPackagesWithTheirStoredNames(): void
    {
        $this->publish('Acme/Tool', '1.0.0', []);
        $this->publish('vendor/one', '2.0.0', []);
        $this->publish('vendor/two', '3.0.0', []);

        $references = $this->facade()->archiveReferencesForPackages(['acme/tool', 'vendor/two', 'vendor/none'], self::ORG_A);

        self::assertEqualsCanonicalizing(
            [['Acme/Tool', '1.0.0'], ['vendor/two', '3.0.0']],
            array_map(static fn (array $row): array => [$row['package_name'], $row['version']], $references),
        );
        self::assertSame([], $this->facade()->archiveReferencesForPackages([], self::ORG_A));
    }

    #[Test]
    public function lowercasesPackageNameAsciiOnly(): void
    {
        $this->publish("Acme/\u{C9}", '1.0.0', []);

        self::assertCount(1, $this->facade()->archiveReferencesForPackages(["acme/\u{C9}"], self::ORG_A));
    }

    #[Test]
    public function failsOnUndecodableDistDataInsteadOfDroppingTheRecordedKey(): void
    {
        $nested = [];
        for ($depth = 0; $depth < 600; ++$depth) {
            $nested = [$nested];
        }
        $this->publish('vendor/one', '1.0.0', []);
        $database = $this->getService(DatabaseInterface::class);
        self::assertInstanceOf(DatabaseInterface::class, $database);
        $database->update('releases')
            ->values([
                'dist_data' => json_encode([
                    'storage' => [
                        'key' => 'some/key.zip',
                    ],
                    'nested'  => $nested,
                ], depth: 1024),
            ])
            ->where('organization_id', self::ORG_A)
            ->run()
        ;

        $this->expectException(JsonException::class);

        $this->facade()->archiveReferencesForPackages(['vendor/one'], self::ORG_A);
    }

    #[Test]
    public function loadsNoEntities(): void
    {
        $this->publish('vendor/one', '1.0.0', []);
        $orm = $this->getService(ORMInterface::class);
        self::assertInstanceOf(ORMInterface::class, $orm);
        $heap = $orm->getHeap();
        self::assertInstanceOf(Traversable::class, $heap);
        self::assertGreaterThan(0, iterator_count($heap));
        $heap->clean();

        self::assertCount(1, $this->facade()->archiveReferencesForPackages(['vendor/one'], self::ORG_A));
        self::assertSame(0, iterator_count($heap));
    }

    /**
     * @param array<string, mixed> $dist
     */
    private function publish(string $packageName, string $version, array $dist, string $organizationId = self::ORG_A): void
    {
        $this->facade()->publish(ReleaseBuilder::make([
            'packageName'    => $packageName,
            'version'        => $version,
            'reference'      => 'ref-' . $version,
            'organizationId' => $organizationId,
            'dist'           => $dist,
        ]));
    }

    private function deactivate(string $packageName, string $version): void
    {
        $repository = $this->getService(ReleaseRepositoryInterface::class);
        self::assertInstanceOf(ReleaseRepositoryInterface::class, $repository);
        $release = $repository->findByPackageAndVersion($packageName, $version, self::ORG_A);
        self::assertInstanceOf(Release::class, $release);
        $release->deactivate();
        $repository->save($release);
    }

    private function facade(): ReleaseApiFacadeInterface
    {
        $facade = $this->getService(ReleaseApiFacadeInterface::class);
        self::assertInstanceOf(ReleaseApiFacadeInterface::class, $facade);

        return $facade;
    }
}
