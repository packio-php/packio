<?php

declare(strict_types=1);

namespace PackioTest\Unit\Registry\Application\Service;

use Cake\Chronos\Chronos;
use Closure;
use InvalidArgumentException;
use Packio\Registry\Api\Dto\ArchiveStorageCleanupStart;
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
use Throwable;

use function array_column;
use function array_diff;
use function array_map;
use function array_sum;
use function array_values;
use function count;
use function sprintf;
use function strlen;

#[CoversClass(ArchiveStorageMaintenanceService::class)]
final class ArchiveStorageMaintenanceServiceTest extends TestCase
{
    private const string ORG    = '018fd3a2-6c1e-7b3a-9f10-2a4b5c6d7e8f';
    private const string ORG_B  = '018fd3a2-6c1e-7b3a-9f10-2a4b5c6d7e90';
    private const string RUN_ID = '0197d9a0-0000-7000-8000-000000000001';

    private InMemoryPackageArchiveStorage $storage;
    private PackageArchiveKeyGenerator $keys;

    /** @var array<string, list<array{version: string, reference: string, storage_key: null|string}>> */
    private array $releases = [];

    /** @var array<string, string> names as stored, where they differ from the path */
    private array $storedNames = [];

    /** @var list<array{string, list<string>}> */
    private array $versionReads = [];

    /** @var list<string> */
    private array $deletingOrganizations = [];

    /** @var list<string> */
    private array $deleteFailures = [];

    private int $missingFiles = 0;

    /** @var list<string> */
    private array $calls = [];

    private ?RuntimeException $releasesError = null;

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
    public function itLoadsVersionsOfSeveralPackagesTogether(): void
    {
        $this->file('acme/one', '1.0.0', 'a');
        $this->file('acme/one', '2.0.0', 'b');
        $this->file('acme/two', '1.0.0', 'c');

        $this->checkedOrphans();

        self::assertSame([[self::ORG, ['acme/one', 'acme/two']]], $this->versionReads);
    }

    #[Test]
    #[DataProvider('packageCounts')]
    public function itReadsVersionsOncePerGroupOfPackages(int $packages, int $reads): void
    {
        $orphans = [];
        for ($i = 0; $i < $packages; ++$i) {
            $name = sprintf('acme/p%04d', $i);
            $this->file($name, '1.0.0', 'live');
            $orphans[]             = $this->file($name, '1.0.0', 'gone');
            $this->releases[$name] = [$this->release('1.0.0', 'live')];
        }

        self::assertSame($orphans, $this->checkedOrphans());
        self::assertCount($reads, $this->versionReads);
        self::assertSame($packages, array_sum(array_map(static fn (array $read): int => count($read[1]), $this->versionReads)));
    }

    /** @return iterable<string, array{int, int}> */
    public static function packageCounts(): iterable
    {
        yield 'a full group' => [200, 1];

        yield 'one more' => [201, 2];

        yield 'several groups' => [450, 3];
    }

    #[Test]
    public function aPackageThatShowsUpAgainInALaterGroupIsReadAgain(): void
    {
        $this->file('acme/one', '1.0.0', 'live');
        for ($i = 0; $i < 200; ++$i) {
            $name = sprintf('acme/p%04d', $i);
            $this->file($name, '1.0.0', 'live');
            $this->releases[$name] = [$this->release('1.0.0', 'live')];
        }
        $this->file('acme/one', '2.0.0', 'live');
        $orphan                     = $this->file('acme/one', '3.0.0', 'gone');
        $this->releases['acme/one'] = [$this->release('1.0.0', 'live'), $this->release('2.0.0', 'live')];

        self::assertSame([$orphan], $this->checkedOrphans());
        self::assertCount(2, $this->versionReads);
    }

    #[Test]
    public function aLargePackageIsReadOnce(): void
    {
        for ($i = 0; $i < 1000; ++$i) {
            $this->file('acme/one', '1.0.' . $i, 'live');
            $this->releases['acme/one'][] = $this->release('1.0.' . $i, 'live');
        }
        $orphan = $this->file('acme/one', '2.0.0', 'gone');

        self::assertSame([$orphan], $this->checkedOrphans());
        self::assertSame([[self::ORG, ['acme/one']]], $this->versionReads);
    }

    #[Test]
    public function neighbouringOrganizationsAreJudgedSeparately(): void
    {
        $this->file('acme/one', '1.0.0', 'live');
        $orphan                     = $this->put($this->keys->key(self::ORG_B, 'acme/one', '1.0.0', 'live'));
        $this->releases['acme/one'] = [$this->release('1.0.0', 'live')];

        self::assertSame([$orphan], $this->checkedOrphans());
        self::assertSame([[self::ORG, ['acme/one']], [self::ORG_B, ['acme/one']]], $this->versionReads);
    }

    #[Test]
    public function anOrganizationBeingDeletedDoesNotHideItsNeighbour(): void
    {
        $this->file('acme/one', '1.0.0', 'gone');
        $orphan                      = $this->put($this->keys->key(self::ORG_B, 'acme/one', '1.0.0', 'gone'));
        $this->deletingOrganizations = [self::ORG];

        self::assertSame([$orphan], $this->checkedOrphans());
    }

    #[Test]
    public function aStoredNameInAnotherCaseProtectsItsFiles(): void
    {
        $this->file('acme/one', '1.0.0', 'live');
        $this->file('acme/two', '1.0.0', 'live');
        $orphan            = $this->file('acme/two', '1.0.0', 'gone');
        $this->storedNames = [
            'acme/two' => " Acme/Two\n",
        ];
        $this->releases = [
            'acme/one' => [$this->release('1.0.0', 'live')],
            'acme/two' => [$this->release('1.0.0', 'live')],
        ];

        self::assertSame([$orphan], $this->checkedOrphans());
    }

    #[Test]
    public function aVersionWithoutAReferenceDoesNotHideOtherPackages(): void
    {
        // Versions are returned in the order of the files: the one without a reference comes first.
        $orphan = $this->file('acme/one', '1.0.0', 'gone');
        $this->file('acme/two', '1.0.0', 'live');
        $this->releases = [
            'acme/one' => [$this->release('1.0.0', '')],
            'acme/two' => [$this->release('1.0.0', 'live')],
        ];

        self::assertSame([$orphan], $this->checkedOrphans());
    }

    #[Test]
    public function aStoredNameWithoutAPathFailsTheCheck(): void
    {
        $this->file('acme/one', '1.0.0', 'live');
        $this->storedNames = [
            'acme/one' => 'broken',
        ];
        $this->releases['acme/one'] = [$this->release('1.0.0', 'live')];

        $repository = $this->repository();
        $repository->expects(self::never())->method('completeCheck');
        $repository->expects(self::once())->method('failCheck')->willReturn(true);

        $this->expectException(InvalidArgumentException::class);

        $this->service($repository)->check(self::RUN_ID);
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

    #[Test]
    public function aCleanupDeletesOnlyListedFilesThatAreStillOrphans(): void
    {
        $orphan    = $this->file('acme/one', '1.0.0', 'a');
        $revived   = $this->file('acme/one', '2.0.0', 'b');
        $rewritten = $this->file('acme/one', '3.0.0', 'c');
        $unlisted  = $this->file('acme/one', '4.0.0', 'd');
        $other     = $this->file('acme/two', '1.0.0', 'e');
        $this->storage->setLastModified($rewritten, new Chronos('2026-12-30 11:00:00', 'UTC'));
        $this->releases['acme/one'] = [$this->release('2.0.0', 'b')];

        $settled = $this->cleaned([$orphan, $revived, $rewritten, $other]);

        self::assertSame([[$orphan, $other], [$revived, $rewritten], []], $settled);
        self::assertFalse($this->storage->exists($orphan));
        self::assertFalse($this->storage->exists($other));
        self::assertTrue($this->storage->exists($revived));
        self::assertTrue($this->storage->exists($rewritten));
        self::assertTrue($this->storage->exists($unlisted));
    }

    #[Test]
    public function aCleanupKeepsFilesOfAnOrganizationBeingDeleted(): void
    {
        $key                         = $this->file('acme/one', '1.0.0', 'a');
        $this->deletingOrganizations = [self::ORG];

        self::assertSame([[], [$key], []], $this->cleaned([$key]));
        self::assertTrue($this->storage->exists($key));
    }

    #[Test]
    public function filesAreListedBeforeVersionsAndVersionsReadBeforeTheOrganizationStatus(): void
    {
        $key     = $this->keys->key(self::ORG, 'acme/one', '1.0.0', 'a');
        $listing = function() use ($key): iterable {
            $this->calls[] = 'files';

            yield new ArchiveObject($key, 7, new Chronos('2026-01-01', 'UTC'));
        };

        self::assertSame([[$key], [], []], $this->cleaned([$key], $this->listingStorage($listing)));
        // A deletion that has already removed the versions is then visible in the status.
        self::assertSame(['files', 'versions', 'organization status'], $this->calls);
    }

    #[Test]
    public function aVersionThatAppearsDuringTheDeletionKeepsItsFile(): void
    {
        $files = [];
        for ($i = 0; $i < 41; ++$i) {
            $files[] = new ArchiveObject(
                $this->keys->key(self::ORG, 'acme/one', '1.0.0', sprintf('ref-%02d', $i)),
                7,
                new Chronos('2026-01-01', 'UTC'),
            );
        }

        $keys     = array_column($files, 'key');
        $revived  = $keys[20];
        $deleted  = [];
        $listings = 0;
        $storage  = $this->createStub(PackageArchiveStorageInterface::class);
        $storage->method('list')->willReturnCallback(static function() use ($files, &$listings): array {
            ++$listings;

            return $files;
        });
        $storage->method('delete')->willReturnCallback(function(string $key) use (&$deleted): void {
            $deleted[]                  = $key;
            $this->releases['acme/one'] = [$this->release('1.0.0', 'ref-20')];
        });

        $expected = array_values(array_diff($keys, [$revived]));
        self::assertSame([$expected, [$revived], []], $this->cleaned($keys, $storage));
        self::assertSame($expected, $deleted);
        self::assertSame(1, $listings);
    }

    #[Test]
    public function aMissingFileCountsAsDeletedWithoutADeletion(): void
    {
        $key     = $this->keys->key(self::ORG, 'acme/one', '1.0.0', 'a');
        $storage = $this->createMock(PackageArchiveStorageInterface::class);
        $storage->method('list')->willReturn([]);
        // A version created after the listing may have just written it.
        $storage->expects(self::never())->method('delete');

        self::assertSame([[$key], [], []], $this->cleaned([$key], $storage));
        self::assertSame(1, $this->missingFiles);
    }

    #[Test]
    public function aFileThatCannotBeDeletedDoesNotStopTheOthers(): void
    {
        $keys = [
            $this->keys->key(self::ORG, 'acme/one', '1.0.0', 'a'),
            $this->keys->key(self::ORG, 'acme/one', '2.0.0', 'b'),
            $this->keys->key(self::ORG, 'acme/two', '1.0.0', 'c'),
        ];
        $storage = $this->createStub(PackageArchiveStorageInterface::class);
        $storage->method('list')->willReturn(array_map(
            static fn (string $key): ArchiveObject => new ArchiveObject($key, 7, new Chronos('2026-01-01', 'UTC')),
            $keys,
        ));
        $storage->method('delete')->willReturnCallback(static function(string $key) use ($keys): void {
            if ($key === $keys[0]) {
                throw new RuntimeException('Access denied.');
            }
        });

        self::assertSame([[$keys[1], $keys[2]], [], [$keys[0]]], $this->cleaned($keys, $storage));
        self::assertSame([$keys[0] . ': Access denied.'], $this->deleteFailures);
    }

    #[Test]
    #[DataProvider('brokenDependencies')]
    public function aCleanupErrorLeavesTheWholeStepInTheList(bool $listingFails): void
    {
        $key     = $this->file('acme/one', '1.0.0', 'a');
        $storage = null;
        if ($listingFails) {
            $storage = $this->createMock(PackageArchiveStorageInterface::class);
            $storage->method('list')->willThrowException(new RuntimeException('Down.'));
            $storage->expects(self::never())->method('delete');
        } else {
            $this->releasesError = new RuntimeException('Down.');
        }

        $repository = $this->cleaningRepository([$key]);
        $repository->expects(self::never())->method('settleCleanup');
        $repository->expects(self::never())->method('completeCleanup');

        try {
            $this->service($repository, $storage)->cleanup(self::RUN_ID, $this->neverFails(), static function(): void {});
            self::fail('The error has been swallowed.');
        } catch (RuntimeException $exception) {
            self::assertSame('Down.', $exception->getMessage());
        }

        self::assertTrue($this->storage->exists($key));
    }

    /** @return iterable<string, array{bool}> */
    public static function brokenDependencies(): iterable
    {
        yield 'file listing' => [true];

        yield 'versions' => [false];
    }

    #[Test]
    public function aCleanupStopsWhenTheStateMovesOnDuringAStep(): void
    {
        $repository = $this->cleaningRepository([]);
        $repository->method('settleCleanup')->willReturn(false);
        $repository->expects(self::never())->method('completeCleanup');

        self::assertNull($this->service($repository)->cleanup(self::RUN_ID, $this->neverFails(), static function(): void {}));
    }

    #[Test]
    #[DataProvider('foreignCleanupStates')]
    public function aCleanupOfAnotherRunOrStatusDeletesNothing(?StorageMaintenance $state): void
    {
        $repository = $this->createMock(StorageMaintenanceRepositoryInterface::class);
        $repository->method('current')->willReturn($state);
        $repository->expects(self::never())->method('orphans');
        $repository->expects(self::never())->method('settleCleanup');
        $repository->expects(self::never())->method('completeCleanup');

        self::assertNull($this->service($repository)->cleanup(self::RUN_ID, $this->neverFails(), static function(): void {}));
    }

    /** @return iterable<string, array{null|StorageMaintenance}> */
    public static function foreignCleanupStates(): iterable
    {
        yield 'no state' => [null];

        yield 'another run' => [new StorageMaintenance('0197d9a0-0000-7000-8000-000000000002', StorageMaintenance::STATUS_CLEANING)];

        yield 'another run, cleaned' => [new StorageMaintenance('0197d9a0-0000-7000-8000-000000000002', StorageMaintenance::STATUS_CLEANED)];

        yield 'not confirmed' => [new StorageMaintenance(self::RUN_ID, StorageMaintenance::STATUS_READY)];

        yield 'checking' => [new StorageMaintenance(self::RUN_ID)];
    }

    #[Test]
    public function aRepeatedCompletedCleanupOnlyReturnsItsState(): void
    {
        $state      = new StorageMaintenance(self::RUN_ID, StorageMaintenance::STATUS_CLEANED);
        $repository = $this->createMock(StorageMaintenanceRepositoryInterface::class);
        $repository->method('current')->willReturn($state);
        $repository->expects(self::never())->method('orphans');
        $repository->expects(self::never())->method('completeCleanup');

        self::assertSame($state, $this->service($repository)->cleanup(self::RUN_ID, $this->neverFails(), static function(): void {}));
    }

    #[Test]
    public function itStartsACleanupOfTheConfirmedReport(): void
    {
        $enqueued  = null;
        $scheduler = $this->createStub(JobSchedulerPort::class);
        $scheduler->method('enqueue')->willReturnCallback(
            static function(string $scope, string $type, array $payload, int $maxAttempts = 3) use (&$enqueued): string {
                $enqueued = [$scope, $type, $payload, $maxAttempts];

                return 'job';
            },
        );
        $repository = $this->createStub(StorageMaintenanceRepositoryInterface::class);
        $repository->method('current')->willReturn($this->readyState());
        $repository->method('startCleanup')->willReturnCallback(
            static fn (string $runId, callable $enqueue): bool => self::RUN_ID === $runId && 'job' === $enqueue(),
        );

        self::assertSame(ArchiveStorageCleanupStart::Started, $this->service($repository, scheduler: $scheduler)->startCleanup(self::RUN_ID));
        self::assertSame([
            'system:storage',
            'storage.archives.cleanup',
            [
                'run_id' => self::RUN_ID,
            ],
            3,
        ], $enqueued);
    }

    #[Test]
    #[DataProvider('refusedCleanups')]
    public function itRefusesACleanup(ArchiveStorageCleanupStart $expected, ?StorageMaintenance $state, bool $jobActive = false): void
    {
        $scheduler = $this->createStub(JobSchedulerPort::class);
        $scheduler->method('isActive')->willReturn($jobActive);
        $repository = $this->createMock(StorageMaintenanceRepositoryInterface::class);
        $repository->method('current')->willReturn($state);
        $repository->expects(self::never())->method('startCleanup');

        self::assertSame($expected, $this->service($repository, scheduler: $scheduler)->startCleanup(self::RUN_ID));
    }

    /** @return iterable<string, array{0: ArchiveStorageCleanupStart, 1: null|StorageMaintenance, 2?: bool}> */
    public static function refusedCleanups(): iterable
    {
        $fresh = new Chronos('2026-12-30 11:00:00', 'UTC');

        yield 'never checked' => [ArchiveStorageCleanupStart::CheckRequired, null];

        yield 'another report' => [ArchiveStorageCleanupStart::CheckRequired, new StorageMaintenance(
            '0197d9a0-0000-7000-8000-000000000002',
            StorageMaintenance::STATUS_READY,
            checkedAt: $fresh,
            foundCount: 1,
        )];

        yield 'older than 24 hours' => [ArchiveStorageCleanupStart::CheckRequired, new StorageMaintenance(
            self::RUN_ID,
            StorageMaintenance::STATUS_READY,
            checkedAt: new Chronos('2026-12-29 11:59:59', 'UTC'),
            foundCount: 1,
        )];

        yield 'nothing found' => [ArchiveStorageCleanupStart::CheckRequired, new StorageMaintenance(
            self::RUN_ID,
            StorageMaintenance::STATUS_READY,
            checkedAt: $fresh,
        )];

        foreach ([StorageMaintenance::STATUS_CLEANED, StorageMaintenance::STATUS_CLEANING, StorageMaintenance::STATUS_FAILED] as $status) {
            yield $status => [ArchiveStorageCleanupStart::CheckRequired, new StorageMaintenance(
                self::RUN_ID,
                $status,
                'dead-job',
                $fresh,
                foundCount: 1,
            )];
        }

        yield 'check running' => [ArchiveStorageCleanupStart::AlreadyRunning, new StorageMaintenance(
            self::RUN_ID,
            StorageMaintenance::STATUS_CHECKING,
            'job',
        ), true];

        yield 'cleanup running' => [ArchiveStorageCleanupStart::AlreadyRunning, new StorageMaintenance(
            self::RUN_ID,
            StorageMaintenance::STATUS_CLEANING,
            'job',
            $fresh,
            foundCount: 1,
        ), true];
    }

    #[Test]
    public function aCleanupStartLostToAnotherOneReportsARunningOperation(): void
    {
        $repository = $this->createStub(StorageMaintenanceRepositoryInterface::class);
        $repository->method('current')->willReturn($this->readyState());
        $repository->method('startCleanup')->willReturn(false);

        self::assertSame(ArchiveStorageCleanupStart::AlreadyRunning, $this->service($repository)->startCleanup(self::RUN_ID));
    }

    /**
     * Runs one step over the given list.
     *
     * @param list<string> $storageKeys
     *
     * @return array{list<string>, list<string>, list<string>} deleted, kept and failed paths
     */
    private function cleaned(array $storageKeys, ?PackageArchiveStorageInterface $storage = null): array
    {
        $settled    = null;
        $repository = $this->cleaningRepository($storageKeys);
        $repository->expects(self::once())->method('settleCleanup')->willReturnCallback(
            static function(string $runId, array $deleted, array $kept, array $failed) use (&$settled): bool {
                $settled = [array_values($deleted), array_values($kept), array_values($failed)];

                return self::RUN_ID === $runId;
            },
        );
        $repository->expects(self::once())->method('completeCleanup')->with(self::RUN_ID)->willReturn(true);

        $state = $this->service($repository, $storage)->cleanup(
            self::RUN_ID,
            function(string $storageKey, Throwable $throwable): void {
                $this->deleteFailures[] = $storageKey . ': ' . $throwable->getMessage();
            },
            function(int $count): void {
                $this->missingFiles += $count;
            },
        );
        self::assertInstanceOf(StorageMaintenance::class, $state);

        return $settled ?? self::fail('The step has not been settled.');
    }

    /** @param list<string> $storageKeys */
    private function cleaningRepository(array $storageKeys): MockObject&StorageMaintenanceRepositoryInterface
    {
        $repository = $this->createMock(StorageMaintenanceRepositoryInterface::class);
        $repository->method('current')->willReturn(new StorageMaintenance(self::RUN_ID, StorageMaintenance::STATUS_CLEANING));
        $repository->expects(self::atLeastOnce())->method('orphans')->with(self::RUN_ID, 500)->willReturn(array_map(
            fn (string $key): array => [
                'storage_key'     => $key,
                'organization_id' => self::ORG,
                'package_name'    => $this->keys->parse($key)['packageName'] ?? '',
            ],
            $storageKeys,
        ));

        return $repository;
    }

    /** @return callable(string, Throwable): void */
    private function neverFails(): callable
    {
        return static function(): void {
            self::fail('No file deletion was expected to fail.');
        };
    }

    private function readyState(): StorageMaintenance
    {
        return new StorageMaintenance(
            self::RUN_ID,
            StorageMaintenance::STATUS_READY,
            'check-job',
            new Chronos('2026-12-29 12:00:00', 'UTC'),
            foundCount: 1,
        );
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
        $releases->method('archiveReferencesForPackages')->willReturnCallback(
            function(string $organizationId, array $packageNames): array {
                $this->versionReads[] = [$organizationId, array_values($packageNames)];
                $this->calls[]        = 'versions';
                if ($this->releasesError instanceof RuntimeException) {
                    throw $this->releasesError;
                }

                $rows = [];
                foreach (self::ORG === $organizationId ? $packageNames : [] as $packageName) {
                    foreach ($this->releases[$packageName] ?? [] as $release) {
                        $rows[] = [
                            'package_name' => $this->storedNames[$packageName] ?? $packageName,
                            ...$release,
                        ];
                    }
                }

                return $rows;
            },
        );
        $organizations = $this->createStub(OrganizationStatusPort::class);
        $organizations->method('isDeleting')->willReturnCallback(
            function(string $organizationId): bool {
                $this->calls[] = 'organization status';

                return [$organizationId] === $this->deletingOrganizations;
            },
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
