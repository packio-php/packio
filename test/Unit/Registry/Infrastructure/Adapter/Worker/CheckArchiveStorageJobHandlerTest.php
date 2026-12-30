<?php

declare(strict_types=1);

namespace PackioTest\Unit\Registry\Infrastructure\Adapter\Worker;

use Packio\Registry\Application\Port\JobSchedulerPort;
use Packio\Registry\Application\Port\OrganizationStatusPort;
use Packio\Registry\Application\Port\ReleaseStorageMetadataPort;
use Packio\Registry\Application\Service\ArchiveStorageMaintenanceService;
use Packio\Registry\Application\Storage\PackageArchiveKeyGenerator;
use Packio\Registry\Application\Storage\PackageArchiveStorageInterface;
use Packio\Registry\Domain\Entity\StorageMaintenance;
use Packio\Registry\Domain\Repository\StorageMaintenanceRepositoryInterface;
use Packio\Registry\Infrastructure\Adapter\Worker\CheckArchiveStorageJobHandler;
use Packio\Worker\Api\Job\JobLoggerInterface;
use Packio\Worker\Api\Job\JobResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(CheckArchiveStorageJobHandler::class)]
final class CheckArchiveStorageJobHandlerTest extends TestCase
{
    private const string RUN_ID = '0197d9a0-0000-7000-8000-000000000001';

    /** @param array<string, mixed> $payload */
    #[Test]
    #[DataProvider('invalidPayloads')]
    public function itRejectsAnInvalidPayloadWithoutRetry(array $payload): void
    {
        $jobResult = $this->handle($payload);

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
        ]);

        self::assertTrue($jobResult->isSuccess());
        self::assertSame([
            'outcome' => 'skipped',
        ], $jobResult->getData());
    }

    #[Test]
    public function itCompletesTheCheck(): void
    {
        $jobResult = $this->handle([
            'run_id' => self::RUN_ID,
        ]);

        self::assertTrue($jobResult->isSuccess());
        self::assertSame([
            'outcome' => 'checked',
        ], $jobResult->getData());
    }

    #[Test]
    public function itDoesNotRetryAFailedCheck(): void
    {
        $storage = $this->createStub(PackageArchiveStorageInterface::class);
        $storage->method('list')->willThrowException(new RuntimeException('Storage is down.'));

        $jobResult = $this->handle([
            'run_id' => self::RUN_ID,
        ], $storage);

        self::assertFalse($jobResult->isSuccess());
        self::assertFalse($jobResult->shouldRetry());
        self::assertSame('Storage is down.', $jobResult->getErrorMessage());
    }

    /** @param array<string, mixed> $payload */
    private function handle(array $payload, ?PackageArchiveStorageInterface $storage = null): JobResult
    {
        $repository = $this->createStub(StorageMaintenanceRepositoryInterface::class);
        $repository->method('current')->willReturn(new StorageMaintenance(self::RUN_ID));
        $repository->method('completeCheck')->willReturn(true);
        $repository->method('failCheck')->willReturn(true);

        return new CheckArchiveStorageJobHandler(new ArchiveStorageMaintenanceService(
            $repository,
            $storage ?? $this->createStub(PackageArchiveStorageInterface::class),
            new PackageArchiveKeyGenerator('private'),
            $this->createStub(ReleaseStorageMetadataPort::class),
            $this->createStub(OrganizationStatusPort::class),
            $this->createStub(JobSchedulerPort::class),
        ))->handle($payload, $this->createStub(JobLoggerInterface::class));
    }
}
