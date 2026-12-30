<?php

declare(strict_types=1);

namespace PackioTest\Unit\Registry\Infrastructure\Adapter\Worker;

use Cake\Chronos\Chronos;
use Packio\Audit\Api\AuditApiFacadeInterface;
use Packio\Registry\Application\Port\JobSchedulerPort;
use Packio\Registry\Application\Port\OrganizationStatusPort;
use Packio\Registry\Application\Port\ReleaseStorageMetadataPort;
use Packio\Registry\Application\Service\ArchiveStorageMaintenanceService;
use Packio\Registry\Application\Storage\ArchiveObject;
use Packio\Registry\Application\Storage\PackageArchiveKeyGenerator;
use Packio\Registry\Application\Storage\PackageArchiveStorageInterface;
use Packio\Registry\Domain\Entity\StorageMaintenance;
use Packio\Registry\Domain\Repository\StorageMaintenanceRepositoryInterface;
use Packio\Registry\Infrastructure\Adapter\Worker\CleanupArchiveStorageJobHandler;
use Packio\Worker\Api\Job\JobLoggerInterface;
use Packio\Worker\Api\Job\JobResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function str_ends_with;

#[CoversClass(CleanupArchiveStorageJobHandler::class)]
final class CleanupArchiveStorageJobHandlerTest extends TestCase
{
    private const string ORG    = '018fd3a2-6c1e-7b3a-9f10-2a4b5c6d7e8f';
    private const string RUN_ID = '0197d9a0-0000-7000-8000-000000000001';

    /** @param array<string, mixed> $payload */
    #[Test]
    #[DataProvider('invalidPayloads')]
    public function itRejectsAnInvalidPayloadWithoutRetry(array $payload): void
    {
        $jobResult = $this->handle($payload, StorageMaintenance::STATUS_CLEANING);

        self::assertFalse($jobResult->isSuccess());
        self::assertFalse($jobResult->shouldRetry());
        self::assertSame('Run ID is required.', $jobResult->getErrorMessage());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidPayloads(): iterable
    {
        yield 'missing' => [[]];

        yield 'empty' => [[
            'run_id' => '',
        ]];

        yield 'not a string' => [[
            'run_id' => 1,
        ]];
    }

    #[Test]
    public function itSucceedsWithoutWorkForAnotherRun(): void
    {
        $jobResult = $this->handle([
            'run_id' => 'another',
        ], StorageMaintenance::STATUS_CLEANING);

        self::assertTrue($jobResult->isSuccess());
        self::assertSame([
            'outcome' => 'skipped',
        ], $jobResult->getData());
    }

    #[Test]
    public function itDefersWhileFilesAreLeft(): void
    {
        self::assertSame(1, $this->handle([
            'run_id' => self::RUN_ID,
        ], StorageMaintenance::STATUS_CLEANING)->deferSeconds());
    }

    #[Test]
    public function itRecordsTheTotalsOfACompletedCleanupOnce(): void
    {
        $auditApiFacade = $this->createMock(AuditApiFacadeInterface::class);
        $auditApiFacade->expects(self::once())->method('recordOnce')->with(
            'storage.cleanup.completed:' . self::RUN_ID,
            'storage.cleanup.completed',
            [
                'run_id'        => self::RUN_ID,
                'deleted_count' => 3,
                'deleted_bytes' => 21,
                'kept_count'    => 2,
                'failed_count'  => 1,
            ],
        )->willReturn(true);

        $jobResult = $this->handle([
            'run_id' => self::RUN_ID,
        ], StorageMaintenance::STATUS_CLEANED, auditApiFacade: $auditApiFacade);

        self::assertTrue($jobResult->isSuccess());
        self::assertNull($jobResult->deferSeconds());
    }

    #[Test]
    public function itRetriesAFailedStep(): void
    {
        $storage = $this->createStub(PackageArchiveStorageInterface::class);
        $storage->method('list')->willThrowException(new RuntimeException('Storage is down.'));

        $jobResult = $this->handle([
            'run_id' => self::RUN_ID,
        ], StorageMaintenance::STATUS_CLEANING, $storage);

        self::assertFalse($jobResult->isSuccess());
        self::assertTrue($jobResult->shouldRetry());
        self::assertNull($jobResult->deferSeconds());
        self::assertSame('Storage is down.', $jobResult->getErrorMessage());
    }

    #[Test]
    public function itLogsFailedDeletionsOncePerStep(): void
    {
        $storage = $this->createStub(PackageArchiveStorageInterface::class);
        $storage->method('list')->willReturn([
            new ArchiveObject($this->key('a'), 7, new Chronos('2026-01-01', 'UTC')),
            new ArchiveObject($this->key('b'), 7, new Chronos('2026-01-01', 'UTC')),
            new ArchiveObject($this->key('c', 'acme/later'), 7, new Chronos('2026-01-01', 'UTC')),
        ]);
        $storage->method('delete')->willThrowException(new RuntimeException('Access denied.'));
        $jobLogger = $this->createMock(JobLoggerInterface::class);
        $jobLogger->expects(self::once())->method('warning')->with('Some archives could not be deleted.', [
            'run_id'      => self::RUN_ID,
            'failed'      => 3,
            'first_path'  => $this->key('a'),
            'first_error' => 'Access denied.',
        ]);

        self::assertSame(1, $this->handle([
            'run_id' => self::RUN_ID,
        ], StorageMaintenance::STATUS_CLEANING, $storage, jobLogger: $jobLogger)->deferSeconds());
    }

    #[Test]
    public function itLogsFilesThatWereAlreadyMissing(): void
    {
        $jobLogger = $this->createMock(JobLoggerInterface::class);
        $jobLogger->expects(self::once())->method('warning')->with('Some listed archives were already missing in the storage.', [
            'run_id'  => self::RUN_ID,
            'missing' => 3,
        ]);

        $this->handle([
            'run_id' => self::RUN_ID,
        ], StorageMaintenance::STATUS_CLEANING, jobLogger: $jobLogger);
    }

    #[Test]
    public function itLogsFailedDeletionsWhenALaterPackageBreaksTheStep(): void
    {
        $storage = $this->createStub(PackageArchiveStorageInterface::class);
        $storage->method('list')->willReturnCallback(fn (string $prefix): array => str_ends_with($prefix, '/acme/demo/')
            ? [
                new ArchiveObject($this->key('a'), 7, new Chronos('2026-01-01', 'UTC')),
                new ArchiveObject($this->key('b'), 7, new Chronos('2026-01-01', 'UTC')),
            ]
            : throw new RuntimeException('Storage is down.'));
        $storage->method('delete')->willThrowException(new RuntimeException('Access denied.'));
        $jobLogger = $this->createMock(JobLoggerInterface::class);
        $jobLogger->expects(self::once())->method('warning')->with('Some archives could not be deleted.', [
            'run_id'      => self::RUN_ID,
            'failed'      => 2,
            'first_path'  => $this->key('a'),
            'first_error' => 'Access denied.',
        ]);

        $jobResult = $this->handle([
            'run_id' => self::RUN_ID,
        ], StorageMaintenance::STATUS_CLEANING, $storage, jobLogger: $jobLogger);

        self::assertTrue($jobResult->shouldRetry());
        self::assertSame('Storage is down.', $jobResult->getErrorMessage());
    }

    /** @param array<string, mixed> $payload */
    private function handle(
        array $payload,
        string $status,
        ?PackageArchiveStorageInterface $storage = null,
        ?AuditApiFacadeInterface $auditApiFacade = null,
        ?JobLoggerInterface $jobLogger = null,
    ): JobResult {
        $repository = $this->createStub(StorageMaintenanceRepositoryInterface::class);
        $repository->method('current')->willReturn(new StorageMaintenance(
            self::RUN_ID,
            $status,
            deletedCount: 3,
            deletedBytes: 21,
            keptCount: 2,
            failedCount: 1,
        ));
        $repository->method('orphans')->willReturn([$this->orphan('a'), $this->orphan('b'), $this->orphan('c', 'acme/later')]);
        $repository->method('settleCleanup')->willReturn(true);

        return new CleanupArchiveStorageJobHandler(new ArchiveStorageMaintenanceService(
            $repository,
            $storage ?? $this->createStub(PackageArchiveStorageInterface::class),
            new PackageArchiveKeyGenerator('private'),
            $this->createStub(ReleaseStorageMetadataPort::class),
            $this->createStub(OrganizationStatusPort::class),
            $this->createStub(JobSchedulerPort::class),
        ), $auditApiFacade ?? $this->createStub(AuditApiFacadeInterface::class))
            ->handle($payload, $jobLogger ?? $this->createStub(JobLoggerInterface::class))
        ;
    }

    /** @return array{storage_key: string, organization_id: string, package_name: string, size: int} */
    private function orphan(string $reference, string $packageName = 'acme/demo'): array
    {
        return [
            'storage_key'     => $this->key($reference, $packageName),
            'organization_id' => self::ORG,
            'package_name'    => $packageName,
            'size'            => 7,
        ];
    }

    private function key(string $reference, string $packageName = 'acme/demo'): string
    {
        return new PackageArchiveKeyGenerator('private')->key(self::ORG, $packageName, '1.0.0', $reference);
    }
}
