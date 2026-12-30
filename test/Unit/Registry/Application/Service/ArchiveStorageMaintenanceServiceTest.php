<?php

declare(strict_types=1);

namespace PackioTest\Unit\Registry\Application\Service;

use Cake\Chronos\Chronos;
use Closure;
use Packio\Registry\Application\Port\JobSchedulerPort;
use Packio\Registry\Application\Port\OrganizationStatusPort;
use Packio\Registry\Application\Port\ReleaseStorageMetadataPort;
use Packio\Registry\Application\Service\ArchiveStorageMaintenanceService;
use Packio\Registry\Application\Storage\ArchiveObject;
use Packio\Registry\Application\Storage\ArchiveObjectMetadata;
use Packio\Registry\Application\Storage\PackageArchiveKeyGenerator;
use Packio\Registry\Application\Storage\PackageArchiveStorageInterface;
use Packio\Registry\Domain\Entity\StorageMaintenance;
use Packio\Registry\Domain\Repository\StorageMaintenanceRepositoryInterface;
use PackioTest\Support\Fake\InMemoryPackageArchiveStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_column;
use function strlen;

#[CoversClass(ArchiveStorageMaintenanceService::class)]
final class ArchiveStorageMaintenanceServiceTest extends TestCase
{
    private const string ORG    = '018fd3a2-6c1e-7b3a-9f10-2a4b5c6d7e8f';
    private const string RUN_ID = '0197d9a0-0000-7000-8000-000000000001';

    private InMemoryPackageArchiveStorage $storage;
    private PackageArchiveKeyGenerator $keys;

    /** @var array<string, list<array{version: string, reference: string, storage_key: null|string}>> */
    private array $releases = [];

    /** @var list<string> */
    private array $loadedPackages = [];

    /** @var list<string> */
    private array $deletingOrganizations = [];

    protected function setUp(): void
    {
        Chronos::setTestNow(new Chronos('2026-12-30 12:00:00', 'UTC'));
        $this->storage = new InMemoryPackageArchiveStorage();
        $this->keys    = new PackageArchiveKeyGenerator('private');
    }

    protected function tearDown(): void
    {
        Chronos::setTestNow();
    }

    #[Test]
    public function itReportsOnlyFilesWithoutAnyVersion(): void
    {
        $live     = $this->file('acme/live', '1.0.0', 'live');
        $recorded = $this->file('acme/live', 'old-name', 'recorded');
        $previous = $this->file('acme/live', 'dev-main', 'previous');
        $removed  = $this->file('acme/removed', '1.0.0', 'removed');

        // The port returns hidden versions like any other.
        $this->releases['acme/live'] = [
            $this->release('1.0.0', 'live'),
            $this->release('dev-main', 'current'),
            $this->release('2.0.0', 'other', $recorded),
        ];

        self::assertSame([$previous, $removed], $this->checkedOrphans());
        self::assertTrue($this->storage->exists($live));
    }

    #[Test]
    public function itReportsTheOwnerAndTheSizeOfAnOrphan(): void
    {
        $key = $this->file('acme/removed', '1.0.0', 'removed');

        $repository = $this->repository();
        $repository->expects(self::once())->method('completeCheck')->with(self::RUN_ID, [
            [
                'storage_key'     => $key,
                'organization_id' => self::ORG,
                'package_name'    => 'acme/removed',
                'size'            => strlen('archive'),
            ],
        ], 0)->willReturn(true);

        self::assertTrue($this->service($repository)->check(self::RUN_ID));
    }

    #[Test]
    #[DataProvider('ages')]
    public function itReportsOnlyFilesKnownToBeOldEnough(?string $lastModified, bool $orphan): void
    {
        $key = $this->file('acme/removed', '1.0.0', 'removed');
        $this->storage->setLastModified($key, null === $lastModified ? null : new Chronos($lastModified, 'UTC'));

        self::assertSame($orphan ? [$key] : [], $this->checkedOrphans());
    }

    /** @return iterable<string, array{null|string, bool}> */
    public static function ages(): iterable
    {
        yield 'exactly 24 hours' => ['2026-12-29 12:00:00', true];

        yield 'a second younger' => ['2026-12-29 12:00:01', false];

        yield 'in the future' => ['2026-12-31 12:00:00', false];

        yield 'unknown' => [null, false];
    }

    #[Test]
    public function itSkipsFilesOfAnOrganizationBeingDeleted(): void
    {
        $this->file('acme/removed', '1.0.0', 'removed');
        $this->deletingOrganizations = [self::ORG];

        self::assertSame([], $this->checkedOrphans());
    }

    #[Test]
    public function itOnlyCountsUnrecognizedFiles(): void
    {
        $this->put('private/org/notes.txt');
        $this->put('private/org/018FD3A2-6C1E-7B3A-9F10-2A4B5C6D7E8F/dist/acme/live/1.0.0_ref.zip');
        $this->put('elsewhere/file.zip');

        $repository = $this->repository();
        $repository->expects(self::once())->method('completeCheck')->with(self::RUN_ID, [], 2)->willReturn(true);

        self::assertTrue($this->service($repository)->check(self::RUN_ID));
    }

    #[Test]
    public function itLoadsVersionsOncePerPackage(): void
    {
        $this->file('acme/one', '1.0.0', 'a');
        $this->file('acme/one', '2.0.0', 'b');
        $this->file('acme/two', '1.0.0', 'c');

        $this->checkedOrphans();

        self::assertSame(['acme/one', 'acme/two'], $this->loadedPackages);
    }

    #[Test]
    public function itStaysCorrectWhenAPackageShowsUpAgain(): void
    {
        $this->file('acme/one', '1.0.0', 'live');
        $orphan = $this->file('acme/two', '1.0.0', 'gone');
        $this->file('acme/one', '2.0.0', 'live');
        $this->releases['acme/one'] = [$this->release('1.0.0', 'live'), $this->release('2.0.0', 'live')];

        self::assertSame([$orphan], $this->checkedOrphans());
    }

    #[Test]
    public function itSeesAVersionCreatedWhileThePackageIsBeingListed(): void
    {
        $old     = new Chronos('2026-01-01', 'UTC');
        $listing = function() use ($old): iterable {
            yield new ArchiveObject($this->keys->key(self::ORG, 'acme/one', '1.0.0', 'a'), 1, $old);

            $this->releases['acme/one'] = [$this->release('1.0.0', 'a'), $this->release('2.0.0', 'b')];

            yield new ArchiveObject($this->keys->key(self::ORG, 'acme/one', '2.0.0', 'b'), 1, $old);
        };

        self::assertSame([], $this->checkedOrphans($this->listingStorage($listing)));
    }

    #[Test]
    public function aVersionWithoutAReferenceDoesNotBreakTheCheck(): void
    {
        $recorded                   = $this->file('acme/one', '1.0.0', 'a');
        $orphan                     = $this->file('acme/one', '1.0.0', 'b');
        $this->releases['acme/one'] = [$this->release('1.0.0', ' ', $recorded)];

        self::assertSame([$orphan], $this->checkedOrphans());
    }

    #[Test]
    public function aListingErrorFailsTheCheckWithoutAList(): void
    {
        $listing = function(): iterable {
            yield new ArchiveObject($this->keys->key(self::ORG, 'acme/one', '1.0.0', 'a'), 1, new Chronos('2026-01-01', 'UTC'));

            throw new RuntimeException('Storage is down.');
        };

        $repository = $this->repository();
        $repository->expects(self::never())->method('completeCheck');
        $repository->expects(self::once())->method('failCheck')->with(self::RUN_ID)->willReturn(true);

        $this->expectExceptionMessage('Storage is down.');

        $this->service($repository, $this->listingStorage($listing))->check(self::RUN_ID);
    }

    #[Test]
    public function theOriginalErrorSurvivesWhenTheFailureCannotBeStored(): void
    {
        $storage = $this->createStub(PackageArchiveStorageInterface::class);
        $storage->method('list')->willThrowException(new RuntimeException('Storage is down.'));
        $repository = $this->createStub(StorageMaintenanceRepositoryInterface::class);
        $repository->method('current')->willReturn(new StorageMaintenance(self::RUN_ID));
        $repository->method('failCheck')->willThrowException(new RuntimeException('Database is down.'));

        try {
            $this->service($repository, $storage)->check(self::RUN_ID);
            self::fail('The error has been swallowed.');
        } catch (RuntimeException $exception) {
            self::assertSame('Storage is down.', $exception->getMessage());
            self::assertSame('Database is down.', $exception->getPrevious()?->getMessage());
        }
    }

    #[Test]
    #[DataProvider('foreignStates')]
    public function itDoesNothingWhenTheStateHasMovedOn(?StorageMaintenance $state): void
    {
        $repository = $this->createMock(StorageMaintenanceRepositoryInterface::class);
        $repository->method('current')->willReturn($state);
        $repository->expects(self::never())->method('completeCheck');
        $repository->expects(self::never())->method('failCheck');
        $storage = $this->createMock(PackageArchiveStorageInterface::class);
        $storage->expects(self::never())->method('list');

        self::assertFalse($this->service($repository, $storage)->check(self::RUN_ID));
    }

    /** @return iterable<string, array{null|StorageMaintenance}> */
    public static function foreignStates(): iterable
    {
        yield 'no state' => [null];

        yield 'another run' => [new StorageMaintenance('0197d9a0-0000-7000-8000-000000000002')];

        yield 'failed' => [new StorageMaintenance(self::RUN_ID, StorageMaintenance::STATUS_FAILED)];

        yield 'cleaning' => [new StorageMaintenance(self::RUN_ID, StorageMaintenance::STATUS_CLEANING)];
    }

    #[Test]
    #[DataProvider('startableStates')]
    public function itStartsACheckWithASingleAttemptJob(?StorageMaintenance $state): void
    {
        $scheduler = $this->createMock(JobSchedulerPort::class);
        $scheduler->method('isActive')->willReturn(false);
        $enqueued = null;
        $scheduler->expects(self::once())->method('enqueue')->willReturnCallback(
            static function(string $scope, string $type, array $payload, int $maxAttempts) use (&$enqueued): string {
                $enqueued = [$scope, $type, $payload, $maxAttempts];

                return 'job';
            },
        );
        $repository = $this->createMock(StorageMaintenanceRepositoryInterface::class);
        $repository->method('current')->willReturn($state);
        $repository->expects(self::once())->method('startCheck')->willReturnCallback(
            static function(?StorageMaintenance $previous, string $runId, callable $enqueue) use ($state): bool {
                self::assertSame($state, $previous);

                return 'job' === $enqueue();
            },
        );

        $runId = $this->service($repository, scheduler: $scheduler)->startCheck();

        self::assertNotNull($runId);
        self::assertNotSame(self::RUN_ID, $runId);
        self::assertSame([
            'system:storage',
            'storage.archives.check',
            [
                'run_id' => $runId,
            ],
            1,
        ], $enqueued);
    }

    /** @return iterable<string, array{null|StorageMaintenance}> */
    public static function startableStates(): iterable
    {
        yield 'first check' => [null];

        yield 'ready' => [new StorageMaintenance(self::RUN_ID, StorageMaintenance::STATUS_READY, 'old-job')];

        yield 'interrupted cleanup' => [new StorageMaintenance(self::RUN_ID, StorageMaintenance::STATUS_CLEANING, 'dead-job')];
    }

    #[Test]
    public function itDoesNotStartACheckWhileAnOperationIsRunning(): void
    {
        $scheduler = $this->createStub(JobSchedulerPort::class);
        $scheduler->method('isActive')->willReturn(true);
        $repository = $this->createMock(StorageMaintenanceRepositoryInterface::class);
        $repository->method('current')->willReturn(new StorageMaintenance(self::RUN_ID, StorageMaintenance::STATUS_CLEANING, 'job'));
        $repository->expects(self::never())->method('startCheck');

        self::assertNull($this->service($repository, scheduler: $scheduler)->startCheck());
    }

    #[Test]
    public function itReportsARunningOperationWhenAnotherStartWins(): void
    {
        $repository = $this->createStub(StorageMaintenanceRepositoryInterface::class);
        $repository->method('startCheck')->willReturn(false);

        self::assertNull($this->service($repository)->startCheck());
    }

    /** @return list<string> */
    private function checkedOrphans(?PackageArchiveStorageInterface $storage = null): array
    {
        $found      = null;
        $repository = $this->repository();
        $repository->expects(self::once())->method('completeCheck')->willReturnCallback(
            static function(string $runId, array $orphans) use (&$found): bool {
                $found = array_column($orphans, 'storage_key');

                return self::RUN_ID === $runId;
            },
        );

        self::assertTrue($this->service($repository, $storage)->check(self::RUN_ID));

        return $found ?? self::fail('The check has not been completed.');
    }

    private function repository(): MockObject&StorageMaintenanceRepositoryInterface
    {
        $repository = $this->createMock(StorageMaintenanceRepositoryInterface::class);
        $repository->method('current')->willReturn(new StorageMaintenance(self::RUN_ID));

        return $repository;
    }

    private function service(
        StorageMaintenanceRepositoryInterface $repository,
        ?PackageArchiveStorageInterface $storage = null,
        ?JobSchedulerPort $scheduler = null,
    ): ArchiveStorageMaintenanceService {
        $releases = $this->createStub(ReleaseStorageMetadataPort::class);
        $releases->method('archiveReferencesForPackage')->willReturnCallback(
            function(string $organizationId, string $packageName): array {
                self::assertSame(self::ORG, $organizationId);
                $this->loadedPackages[] = $packageName;

                return $this->releases[$packageName] ?? [];
            },
        );
        $organizations = $this->createStub(OrganizationStatusPort::class);
        $organizations->method('isDeleting')->willReturnCallback(
            fn (string $organizationId): bool => [$organizationId] === $this->deletingOrganizations,
        );

        return new ArchiveStorageMaintenanceService(
            $repository,
            $storage ?? $this->storage,
            $this->keys,
            $releases,
            $organizations,
            $scheduler ?? $this->createStub(JobSchedulerPort::class),
        );
    }

    /** @param Closure(): iterable<ArchiveObject> $listing */
    private function listingStorage(Closure $listing): PackageArchiveStorageInterface
    {
        $storage = $this->createStub(PackageArchiveStorageInterface::class);
        $storage->method('list')->willReturnCallback($listing);

        return $storage;
    }

    /** @return array{version: string, reference: string, storage_key: null|string} */
    private function release(string $version, string $reference, ?string $storageKey = null): array
    {
        return [
            'version'     => $version,
            'reference'   => $reference,
            'storage_key' => $storageKey,
        ];
    }

    private function file(string $packageName, string $version, string $reference): string
    {
        return $this->put($this->keys->key(self::ORG, $packageName, $version, $reference));
    }

    /** Old enough unless a test says otherwise. */
    private function put(string $key): string
    {
        $this->storage->put($key, 'archive', new ArchiveObjectMetadata('application/zip'));
        $this->storage->setLastModified($key, new Chronos('2026-01-01', 'UTC'));

        return $key;
    }
}
