<?php

declare(strict_types=1);

namespace PackioTest\Unit\Registry\Infrastructure\Facade;

use Cake\Chronos\Chronos;
use Packio\Registry\Api\Dto\ArchiveStorageStatus;
use Packio\Registry\Application\Port\JobSchedulerPort;
use Packio\Registry\Application\Port\OrganizationStatusPort;
use Packio\Registry\Application\Port\ReleaseStorageMetadataPort;
use Packio\Registry\Application\Service\ArchiveStorageMaintenanceService;
use Packio\Registry\Application\Storage\PackageArchiveKeyGenerator;
use Packio\Registry\Domain\Entity\StorageMaintenance;
use Packio\Registry\Domain\Repository\StorageMaintenanceRepositoryInterface;
use Packio\Registry\Infrastructure\Facade\ArchiveStorageMaintenanceApiFacade;
use PackioTest\Support\Fake\InMemoryPackageArchiveStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ArchiveStorageMaintenanceApiFacade::class)]
final class ArchiveStorageMaintenanceApiFacadeTest extends TestCase
{
    private const string RUN_ID = '0197d9a0-0000-7000-8000-000000000001';

    protected function setUp(): void
    {
        Chronos::setTestNow(new Chronos('2026-12-30 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Chronos::setTestNow();
    }

    #[Test]
    #[DataProvider('statuses')]
    public function itComputesTheStatus(
        ArchiveStorageStatus $expected,
        ?string $status,
        bool $jobActive = false,
        ?string $checkedAt = null,
    ): void {
        $state = null === $status ? null : new StorageMaintenance(
            self::RUN_ID,
            $status,
            'job',
            null === $checkedAt ? null : new Chronos($checkedAt, 'UTC'),
        );

        self::assertSame($expected, $this->facade([$state, $state], $jobActive)->report()->status);
    }

    /** @return iterable<string, array{0: ArchiveStorageStatus, 1: null|string, 2?: bool, 3?: string}> */
    public static function statuses(): iterable
    {
        yield 'never' => [ArchiveStorageStatus::Never, null];

        yield 'checking' => [ArchiveStorageStatus::Checking, StorageMaintenance::STATUS_CHECKING, true];

        yield 'check interrupted' => [ArchiveStorageStatus::Interrupted, StorageMaintenance::STATUS_CHECKING];

        yield 'cleaning' => [ArchiveStorageStatus::Cleaning, StorageMaintenance::STATUS_CLEANING, true];

        yield 'cleanup interrupted' => [ArchiveStorageStatus::Interrupted, StorageMaintenance::STATUS_CLEANING];

        yield 'ready for exactly 24 hours' => [ArchiveStorageStatus::Ready, StorageMaintenance::STATUS_READY, false, '2026-12-29 12:00:00'];

        yield 'expired' => [ArchiveStorageStatus::Expired, StorageMaintenance::STATUS_READY, false, '2026-12-29 11:59:59'];

        yield 'cleaned long ago' => [ArchiveStorageStatus::Cleaned, StorageMaintenance::STATUS_CLEANED, false, '2026-01-01'];

        yield 'failed' => [ArchiveStorageStatus::Failed, StorageMaintenance::STATUS_FAILED];
    }

    #[Test]
    public function aCheckFinishedBetweenTheReadsIsNotInterrupted(): void
    {
        $report = $this->facade([
            new StorageMaintenance(self::RUN_ID, StorageMaintenance::STATUS_CHECKING, 'job'),
            new StorageMaintenance(self::RUN_ID, StorageMaintenance::STATUS_READY, 'job', Chronos::now('UTC'), foundCount: 3),
        ], false)->report();

        self::assertSame(ArchiveStorageStatus::Ready, $report->status);
        self::assertSame(3, $report->foundCount);
    }

    /** @param list<null|StorageMaintenance> $states */
    private function facade(array $states, bool $jobActive): ArchiveStorageMaintenanceApiFacade
    {
        $repository = $this->createStub(StorageMaintenanceRepositoryInterface::class);
        $repository->method('current')->willReturnOnConsecutiveCalls(...$states);
        $scheduler = $this->createStub(JobSchedulerPort::class);
        $scheduler->method('isActive')->willReturn($jobActive);

        return new ArchiveStorageMaintenanceApiFacade(new ArchiveStorageMaintenanceService(
            $repository,
            new InMemoryPackageArchiveStorage(),
            new PackageArchiveKeyGenerator('private'),
            $this->createStub(ReleaseStorageMetadataPort::class),
            $this->createStub(OrganizationStatusPort::class),
            $scheduler,
        ), $repository);
    }
}
