<?php

declare(strict_types=1);

namespace PackioTest\Integration\Registry\Infrastructure\Facade;

use Cake\Chronos\Chronos;
use Packio\Registry\Api\ArchiveStorageMaintenanceApiFacadeInterface;
use Packio\Registry\Api\Dto\ArchiveStorageStatus;
use Packio\Registry\Application\Storage\ArchiveObjectMetadata;
use Packio\Registry\Application\Storage\PackageArchiveKeyGenerator;
use Packio\Registry\Application\Storage\PackageArchiveStorageInterface;
use Packio\Registry\Domain\Repository\StorageMaintenanceRepositoryInterface;
use Packio\Registry\Infrastructure\Adapter\Worker\CheckArchiveStorageJobHandler;
use Packio\Release\Api\ReleaseApiFacadeInterface;
use Packio\Release\Domain\Entity\Release;
use Packio\Release\Domain\Repository\ReleaseRepositoryInterface;
use Packio\Worker\Api\Job\JobLoggerInterface;
use Packio\Worker\Api\JobApiFacadeInterface;
use PackioTest\Support\Base\IntegrationTestCase;
use PackioTest\Support\Builder\ReleaseBuilder;
use PackioTest\Support\Fake\InMemoryPackageArchiveStorage;
use PHPUnit\Framework\Attributes\Test;

use function array_column;

final class ArchiveStorageMaintenanceApiFacadeTest extends IntegrationTestCase
{
    private const string ORG_A = '0197d9a0-0000-7000-8000-00000000000a';
    private const string ORG_B = '0197d9a0-0000-7000-8000-00000000000b';

    private InMemoryPackageArchiveStorage $storage;

    protected function setUp(): void
    {
        $this->storage          = new InMemoryPackageArchiveStorage();
        $this->serviceOverrides = [
            PackageArchiveStorageInterface::class => $this->storage,
            PackageArchiveKeyGenerator::class     => new PackageArchiveKeyGenerator('private'),
        ];
        parent::setUp();
    }

    protected function tearDown(): void
    {
        Chronos::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function itStartsAndRunsACheck(): void
    {
        $key = 'private/org/' . self::ORG_A . '/dist/acme/removed/1.0.0_ref.zip';
        $this->storage->put($key, 'archive', new ArchiveObjectMetadata());
        $this->storage->setLastModified($key, Chronos::now('UTC')->subDays(2));

        $facade = $this->facade();
        self::assertSame(ArchiveStorageStatus::Never, $facade->report()->status);

        $runId = $facade->startCheck();
        self::assertNotNull($runId);
        self::assertNull($facade->startCheck());

        $report = $facade->report();
        self::assertSame(ArchiveStorageStatus::Checking, $report->status);
        self::assertSame($runId, $report->runId);

        $jobs = $this->getService(JobApiFacadeInterface::class);
        self::assertInstanceOf(JobApiFacadeInterface::class, $jobs);
        $job = $jobs->findById((string) $report->jobId);
        self::assertSame(['storage.archives.check', 'system:storage', 1], [$job?->type, $job?->organizationId, $job?->maxAttempts]);

        $handler = $this->getService(CheckArchiveStorageJobHandler::class);
        self::assertInstanceOf(CheckArchiveStorageJobHandler::class, $handler);
        $jobResult = $handler->handle([
            'run_id' => $runId,
        ], $this->createStub(JobLoggerInterface::class));
        self::assertSame([
            'outcome' => 'checked',
        ], $jobResult->getData());

        $report = $facade->report();
        self::assertSame(ArchiveStorageStatus::Ready, $report->status);
        self::assertSame([1, 7, 1], [$report->foundCount, $report->foundBytes, $report->remainingCount]);
        self::assertSame(self::ORG_A, $report->organizations->items[0]['id']);
        self::assertTrue($this->storage->exists($key));

        Chronos::setTestNow(Chronos::now('UTC')->addHours(25));
        self::assertSame(ArchiveStorageStatus::Expired, $facade->report()->status);
        self::assertNotNull($facade->startCheck());
        self::assertSame([], $facade->report()->organizations->items);
    }

    #[Test]
    public function itKeepsTheArchiveOfAHiddenVersion(): void
    {
        $releaseFacade = $this->getService(ReleaseApiFacadeInterface::class);
        self::assertInstanceOf(ReleaseApiFacadeInterface::class, $releaseFacade);
        $releaseFacade->publish(ReleaseBuilder::make([
            'packageName'    => 'acme/demo',
            'version'        => '1.0.0',
            'reference'      => 'hidden',
            'organizationId' => self::ORG_A,
            'dist'           => [],
        ]));

        $releases = $this->getService(ReleaseRepositoryInterface::class);
        self::assertInstanceOf(ReleaseRepositoryInterface::class, $releases);
        $release = $releases->findByPackageAndVersion('acme/demo', '1.0.0', self::ORG_A);
        self::assertInstanceOf(Release::class, $release);
        $release->deactivate();
        $releases->save($release);

        $keys = new PackageArchiveKeyGenerator('private');
        foreach (['hidden', 'gone'] as $reference) {
            $key = $keys->key(self::ORG_A, 'acme/demo', '1.0.0', $reference);
            $this->storage->put($key, 'archive', new ArchiveObjectMetadata());
            $this->storage->setLastModified($key, Chronos::now('UTC')->subDays(2));
        }

        $runId   = (string) $this->facade()->startCheck();
        $handler = $this->getService(CheckArchiveStorageJobHandler::class);
        self::assertInstanceOf(CheckArchiveStorageJobHandler::class, $handler);
        $handler->handle([
            'run_id' => $runId,
        ], $this->createStub(JobLoggerInterface::class));

        $repository = $this->getService(StorageMaintenanceRepositoryInterface::class);
        self::assertInstanceOf(StorageMaintenanceRepositoryInterface::class, $repository);
        self::assertSame(
            [$keys->key(self::ORG_A, 'acme/demo', '1.0.0', 'gone')],
            array_column($repository->orphans($runId, 10), 'storage_key'),
        );
    }

    #[Test]
    public function itBreaksTheReportDownByOrganizationAndPackage(): void
    {
        $facade     = $this->facade();
        $runId      = (string) $facade->startCheck();
        $repository = $this->getService(StorageMaintenanceRepositoryInterface::class);
        self::assertInstanceOf(StorageMaintenanceRepositoryInterface::class, $repository);
        $repository->completeCheck($runId, [
            $this->orphan('a', self::ORG_A, 'acme/small', 10),
            $this->orphan('b', self::ORG_B, 'acme/one', 20),
            $this->orphan('c', self::ORG_B, 'acme/two', 30),
            $this->orphan('d', self::ORG_B, 'acme/two', 40),
        ], 5);

        $report = $facade->report(1, 1);
        self::assertSame([4, 100, 4, 5], [$report->foundCount, $report->foundBytes, $report->remainingCount, $report->unrecognizedCount]);
        self::assertSame(2, $report->organizations->total);
        self::assertSame([
            [
                'id'       => self::ORG_B,
                'count'    => 3,
                'bytes'    => 90,
                'packages' => [
                    [
                        'name'  => 'acme/two',
                        'count' => 2,
                        'bytes' => 70,
                    ],
                    [
                        'name'  => 'acme/one',
                        'count' => 1,
                        'bytes' => 20,
                    ],
                ],
            ],
        ], $report->organizations->items);

        $lastPage = $facade->report(9, 1)->organizations;
        self::assertSame(2, $lastPage->currentPage);
        self::assertSame(self::ORG_A, $lastPage->items[0]['id']);
    }

    /** @return array{storage_key: string, organization_id: string, package_name: string, size: int} */
    private function orphan(string $key, string $organizationId, string $packageName, int $size): array
    {
        return [
            'storage_key'     => $key,
            'organization_id' => $organizationId,
            'package_name'    => $packageName,
            'size'            => $size,
        ];
    }

    private function facade(): ArchiveStorageMaintenanceApiFacadeInterface
    {
        $facade = $this->getService(ArchiveStorageMaintenanceApiFacadeInterface::class);
        self::assertInstanceOf(ArchiveStorageMaintenanceApiFacadeInterface::class, $facade);

        return $facade;
    }
}
