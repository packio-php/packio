<?php

declare(strict_types=1);

namespace PackioTest\Integration\Registry\Infrastructure\Adapter\Worker;

use FilesystemIterator;
use Packio\Audit\Api\AuditApiFacadeInterface;
use Packio\Audit\Api\Dto\AuditEntryDto;
use Packio\Registry\Api\ArchiveStorageMaintenanceApiFacadeInterface;
use Packio\Registry\Api\Dto\ArchiveStorageCleanupStart;
use Packio\Registry\Api\Dto\ArchiveStorageStatus;
use Packio\Registry\Application\Storage\ArchiveObjectMetadata;
use Packio\Registry\Application\Storage\PackageArchiveKeyGenerator;
use Packio\Registry\Application\Storage\PackageArchiveStorageInterface;
use Packio\Registry\Infrastructure\Storage\LocalPackageArchiveStorage;
use Packio\Release\Api\ReleaseApiFacadeInterface;
use Packio\Release\Domain\Entity\Release;
use Packio\Release\Domain\Repository\ReleaseRepositoryInterface;
use Packio\Worker\Api\JobApiFacadeInterface;
use Packio\Worker\Application\JobProcessor;
use Packio\Worker\Domain\Entity\Job;
use Packio\Worker\Domain\Repository\JobRepositoryInterface;
use PackioTest\Support\Base\IntegrationTestCase;
use PackioTest\Support\Builder\ReleaseBuilder;
use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

use function array_filter;
use function array_map;
use function array_values;
use function bin2hex;
use function is_file;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sprintf;
use function sys_get_temp_dir;
use function time;
use function touch;
use function unlink;

/**
 * Runs the real jobs on a temporary local storage.
 */
final class CleanupArchiveStorageJobHandlerTest extends IntegrationTestCase
{
    private const string ORG = '0197d9a0-0000-7000-8000-00000000000a';

    private string $archiveRoot;

    private LocalPackageArchiveStorage $storage;

    protected function setUp(): void
    {
        // Never the developer's own archive directory.
        $this->archiveRoot = sys_get_temp_dir() . '/packio-storage-cleanup-' . bin2hex(random_bytes(8));
        mkdir($this->archiveRoot);
        $this->storage          = new LocalPackageArchiveStorage($this->archiveRoot);
        $this->serviceOverrides = [
            PackageArchiveStorageInterface::class => $this->storage,
            PackageArchiveKeyGenerator::class     => new PackageArchiveKeyGenerator('private'),
        ];
        parent::setUp();

        self::assertSame($this->storage, $this->getService(PackageArchiveStorageInterface::class));
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        /** @var iterable<SplFileInfo> $entries */
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->archiveRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($this->archiveRoot);
    }

    #[Test]
    public function itDeletesConfirmedOrphansAndKeepsEveryVersion(): void
    {
        $this->publish('live');
        $this->publish('hidden', active: false);
        $live    = $this->file('live');
        $hidden  = $this->file('hidden');
        $orphan  = $this->file('orphan');
        $revived = $this->file('revived');

        $runId = $this->checked();
        self::assertSame(2, $this->facade()->report()->foundCount);
        $this->publish('revived');

        self::assertSame(ArchiveStorageCleanupStart::Started, $this->facade()->startCleanup($runId));
        self::assertSame(ArchiveStorageCleanupStart::AlreadyRunning, $this->facade()->startCleanup($runId));
        self::assertNull($this->facade()->startCheck());
        self::assertSame(ArchiveStorageStatus::Cleaning, $this->facade()->report()->status);

        self::assertSame(Job::STATUS_COMPLETED, $this->runJob()->status());

        $report = $this->facade()->report();
        self::assertSame(ArchiveStorageStatus::Cleaned, $report->status);
        self::assertSame([1, 7, 1, 0, 0], [
            $report->deletedCount,
            $report->deletedBytes,
            $report->keptCount,
            $report->failedCount,
            $report->remainingCount,
        ]);
        self::assertFalse($this->storage->exists($orphan));
        self::assertFalse(is_file($this->archiveRoot . '/' . $orphan . '.metadata.json'));
        foreach ([$live, $hidden, $revived] as $key) {
            self::assertTrue($this->storage->exists($key));
        }

        self::assertSame(ArchiveStorageCleanupStart::CheckRequired, $this->facade()->startCleanup($runId));
    }

    #[Test]
    public function aLongListIsDeletedInStepsAndCountedOnceAfterAnInterruption(): void
    {
        $keys = [];
        for ($i = 0; $i < 501; ++$i) {
            $keys[] = $this->file(sprintf('ref-%03d', $i));
        }

        $runId = $this->checked();
        $this->facade()->startCleanup($runId);
        // As if the worker had died after these deletions, before the totals were stored.
        $this->storage->delete($keys[0]);
        $this->storage->delete($keys[1]);

        $job = $this->runJob();
        self::assertTrue($job->isPending());
        self::assertSame(0, $job->attemptCount());
        $report = $this->facade()->report();
        self::assertSame(ArchiveStorageStatus::Cleaning, $report->status);
        self::assertSame([500, 3500, 1], [$report->deletedCount, $report->deletedBytes, $report->remainingCount]);
        self::assertSame([], $this->completedEvents());

        // An administrator restarts the job from the job page: a second copy with the same payload.
        $copy = $this->jobs()->restartAsAdmin($job->getIdentifier()->toString(), 'admin');
        self::assertSame(Job::STATUS_COMPLETED, $this->runJob($copy?->id)->status());
        self::assertSame(Job::STATUS_COMPLETED, $this->runJob()->status());

        $report = $this->facade()->report();
        self::assertSame(ArchiveStorageStatus::Cleaned, $report->status);
        self::assertSame([501, 3507, 0], [$report->deletedCount, $report->deletedBytes, $report->remainingCount]);
        self::assertSame([
            [
                'run_id'        => $runId,
                'deleted_count' => 501,
                'deleted_bytes' => 3507,
                'kept_count'    => 0,
                'failed_count'  => 0,
            ],
        ], $this->completedEvents());
    }

    #[Test]
    public function aCleanupThatKeepsFailingIsShownAsInterruptedAndCanBeResumed(): void
    {
        $orphan = $this->file('orphan');
        $runId  = $this->checked();
        $this->facade()->startCleanup($runId);
        $jobId = (string) $this->facade()->report()->jobId;

        $broken = $this->createStub(PackageArchiveStorageInterface::class);
        $broken->method('list')->willThrowException(new RuntimeException('Storage is down.'));
        $this->useStorage($broken);

        foreach ([1, 2] as $attempt) {
            self::assertTrue($this->runJob($jobId)->isPending(), sprintf('Attempt %d has to be retried.', $attempt));
            self::assertSame(ArchiveStorageStatus::Cleaning, $this->facade()->report()->status);
        }

        self::assertSame(Job::STATUS_FAILED, $this->runJob($jobId)->status());
        $report = $this->facade()->report();
        self::assertSame(ArchiveStorageStatus::Interrupted, $report->status);
        self::assertSame([0, 1], [$report->deletedCount, $report->remainingCount]);
        self::assertTrue($this->storage->exists($orphan));

        $this->useStorage($this->storage);
        $copy = $this->jobs()->restartAsAdmin($jobId, 'admin');
        self::assertSame(Job::STATUS_COMPLETED, $this->runJob($copy?->id)->status());
        self::assertSame(ArchiveStorageStatus::Cleaned, $this->facade()->report()->status);
        self::assertFalse($this->storage->exists($orphan));
    }

    #[Test]
    public function aCleanupJobOfAnOldRunDeletesNothing(): void
    {
        $orphan = $this->file('orphan');
        $oldId  = $this->checked();
        $this->checked();

        $job = $this->jobs()->enqueue('system:storage', 'storage.archives.cleanup', [
            'run_id' => $oldId,
        ]);
        self::assertSame(Job::STATUS_COMPLETED, $this->runJob($job->id)->status());

        self::assertTrue($this->storage->exists($orphan));
        self::assertSame(ArchiveStorageStatus::Ready, $this->facade()->report()->status);
        self::assertSame([], $this->completedEvents());
    }

    private function checked(): string
    {
        $runId = $this->facade()->startCheck();
        self::assertNotNull($runId);
        self::assertSame(Job::STATUS_COMPLETED, $this->runJob()->status());
        self::assertSame(ArchiveStorageStatus::Ready, $this->facade()->report()->status);

        return $runId;
    }

    /** Runs one attempt of the given job, by default of the current operation. */
    private function runJob(?string $jobId = null): Job
    {
        $repository = $this->getService(JobRepositoryInterface::class);
        self::assertInstanceOf(JobRepositoryInterface::class, $repository);
        $processor = $this->getService(JobProcessor::class);
        self::assertInstanceOf(JobProcessor::class, $processor);

        $job = $repository->findById($jobId ?? (string) $this->facade()->report()->jobId);
        self::assertInstanceOf(Job::class, $job);
        $job->markRunning('test');
        $repository->save($job);
        $processor->process($job);

        return $job;
    }

    /** An archive that is two days old. */
    private function file(string $reference): string
    {
        $key = new PackageArchiveKeyGenerator('private')->key(self::ORG, 'acme/demo', $reference, $reference);
        $this->storage->put($key, 'archive', new ArchiveObjectMetadata('application/zip'));
        touch($this->archiveRoot . '/' . $key, time() - 172_800);

        return $key;
    }

    private function publish(string $reference, bool $active = true): void
    {
        $releaseFacade = $this->getService(ReleaseApiFacadeInterface::class);
        self::assertInstanceOf(ReleaseApiFacadeInterface::class, $releaseFacade);
        $releaseFacade->publish(ReleaseBuilder::make([
            'packageName'    => 'acme/demo',
            'version'        => $reference,
            'reference'      => $reference,
            'organizationId' => self::ORG,
            'dist'           => [],
        ]));

        if ($active) {
            return;
        }

        $releases = $this->getService(ReleaseRepositoryInterface::class);
        self::assertInstanceOf(ReleaseRepositoryInterface::class, $releases);
        $release = $releases->findByPackageAndVersion('acme/demo', $reference, self::ORG);
        self::assertInstanceOf(Release::class, $release);
        $release->deactivate();
        $releases->save($release);
    }

    private function useStorage(PackageArchiveStorageInterface $packageArchiveStorage): void
    {
        $this->serviceOverrides[PackageArchiveStorageInterface::class] = $packageArchiveStorage;
        $this->rebuildContainer();
        self::assertSame($packageArchiveStorage, $this->getService(PackageArchiveStorageInterface::class));
    }

    /** @return list<array<string, mixed>> */
    private function completedEvents(): array
    {
        $audit = $this->getService(AuditApiFacadeInterface::class);
        self::assertInstanceOf(AuditApiFacadeInterface::class, $audit);

        return array_map(
            static fn (AuditEntryDto $auditEntryDto): array => $auditEntryDto->context,
            array_values(array_filter(
                $audit->recent(50),
                static fn (AuditEntryDto $auditEntryDto): bool => 'storage.cleanup.completed' === $auditEntryDto->event,
            )),
        );
    }

    private function facade(): ArchiveStorageMaintenanceApiFacadeInterface
    {
        $facade = $this->getService(ArchiveStorageMaintenanceApiFacadeInterface::class);
        self::assertInstanceOf(ArchiveStorageMaintenanceApiFacadeInterface::class, $facade);

        return $facade;
    }

    private function jobs(): JobApiFacadeInterface
    {
        $jobs = $this->getService(JobApiFacadeInterface::class);
        self::assertInstanceOf(JobApiFacadeInterface::class, $jobs);

        return $jobs;
    }
}
