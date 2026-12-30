<?php

declare(strict_types=1);

namespace PackioTest\Integration\Registry\Infrastructure\Persistence\Cycle;

use Cake\Chronos\Chronos;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\DatabaseProviderInterface;
use Cycle\Database\Exception\StatementException;
use Packio\Registry\Domain\Entity\StorageMaintenance;
use Packio\Registry\Domain\Repository\StorageMaintenanceRepositoryInterface;
use Packio\Worker\Api\JobApiFacadeInterface;
use PackioTest\Support\Base\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Ramsey\Uuid\Uuid;
use RuntimeException;

use function array_column;
use function sprintf;

final class StorageMaintenanceRepositoryTest extends IntegrationTestCase
{
    private const string ORG_A = '0197d9a0-0000-7000-8000-00000000000a';
    private const string ORG_B = '0197d9a0-0000-7000-8000-00000000000b';

    #[Test]
    public function itHasNoStateBeforeTheFirstCheck(): void
    {
        self::assertNull($this->repository()->current());
    }

    #[Test]
    public function itStartsTheFirstCheckOnlyOnce(): void
    {
        $runId = $this->uuid();

        self::assertTrue($this->repository()->startCheck(null, $runId, static fn (): string => 'job-1'));
        self::assertFalse($this->repository()->startCheck(null, $this->uuid(), $this->neverEnqueue()));

        $state = $this->state();
        self::assertSame($runId, $state->runId());
        self::assertSame(StorageMaintenance::STATUS_CHECKING, $state->status());
        self::assertSame('job-1', $state->jobId());
        self::assertNull($state->checkedAt());
    }

    #[Test]
    public function onlyOneOfTwoStartsFromTheSameStateWins(): void
    {
        $this->readyRun([$this->orphan('a', 10)]);
        $seen  = $this->state();
        $runId = $this->uuid();

        self::assertTrue($this->repository()->startCheck($seen, $runId, static fn (): string => 'job-2'));
        self::assertFalse($this->repository()->startCheck($seen, $this->uuid(), $this->neverEnqueue()));

        $state = $this->state();
        self::assertSame($runId, $state->runId());
        self::assertSame('job-2', $state->jobId());
        self::assertNull($state->checkedAt());
        self::assertSame([0, 0, 0], [$state->foundCount(), $state->foundBytes(), $state->unrecognizedCount()]);
    }

    #[Test]
    public function aCheckDoesNotReplaceACleanupStartedMeanwhile(): void
    {
        $runId = $this->readyRun([$this->orphan('a', 10)]);
        $seen  = $this->state();

        self::assertTrue($this->repository()->startCleanup($runId, static fn (): string => 'cleanup-job'));
        self::assertFalse($this->repository()->startCheck($seen, $this->uuid(), $this->neverEnqueue()));
        self::assertSame(StorageMaintenance::STATUS_CLEANING, $this->state()->status());
    }

    #[Test]
    #[DataProvider('firstOrRepeatedStart')]
    public function aConcurrentStartWaitsAndTheJobIsInvisibleUntilCommit(bool $hasState): void
    {
        if ($hasState) {
            $this->readyRun([]);
        }

        $seen       = $this->repository()->current();
        $repository = $this->repository();
        $jobs       = $this->jobs();

        // A second container has its own connection.
        $this->rebuildContainer();
        $otherRepository = $this->repository();
        $otherJobs       = $this->jobs();
        $this->database()->execute("SET lock_timeout = '100ms'");

        $jobId   = '';
        $blocked = false;
        $started = $repository->startCheck(
            $seen,
            $this->uuid(),
            function() use ($jobs, $otherJobs, $otherRepository, $seen, &$jobId, &$blocked): string {
                $jobId = $jobs->enqueue('system:storage', 'storage.archives.check', [])->id;
                self::assertNotNull($jobs->findById($jobId));
                self::assertNull($otherJobs->findById($jobId));

                try {
                    $otherRepository->startCheck($seen, $this->uuid(), $this->neverEnqueue());
                } catch (StatementException $exception) {
                    self::assertStringContainsString('lock timeout', $exception->getMessage());
                    $blocked = true;
                }

                return $jobId;
            },
        );

        self::assertTrue($started);
        self::assertTrue($blocked);
        self::assertNotNull($otherJobs->findById($jobId));
        self::assertSame($jobId, $otherRepository->current()?->jobId());
        self::assertFalse($otherRepository->startCheck($seen, $this->uuid(), $this->neverEnqueue()));
    }

    /** @return iterable<string, array{bool}> */
    public static function firstOrRepeatedStart(): iterable
    {
        yield 'first start' => [false];

        yield 'repeated start' => [true];
    }

    #[Test]
    public function aFailureAfterEnqueueRollsBackTheJobAndTheState(): void
    {
        $runId = $this->readyRun([$this->orphan('a', 10)]);
        $seen  = $this->state();
        $fail  = function(): string {
            $this->jobs()->enqueue('system:storage', 'storage.archives.check', []);

            throw new RuntimeException('enqueue failed');
        };

        foreach ([
            fn (): bool => $this->repository()->startCheck($seen, $this->uuid(), $fail),
            fn (): bool => $this->repository()->startCleanup($runId, $fail),
        ] as $start) {
            try {
                $start();
                self::fail('The failure has to reach the caller.');
            } catch (RuntimeException $exception) {
                self::assertSame('enqueue failed', $exception->getMessage());
            }

            self::assertSame(0, $this->database()->select()->from('jobs')->count());
            self::assertEquals($seen, $this->state());
        }
    }

    #[Test]
    public function aCompletedCheckReplacesThePreviousList(): void
    {
        $previousRunId = $this->readyRun([$this->orphan('old', 10), $this->orphan('both', 10)]);
        $runId         = $this->readyRun([$this->orphan('both', 3), $this->orphan('new', 4)], 7);

        $state = $this->state();
        self::assertSame(StorageMaintenance::STATUS_READY, $state->status());
        self::assertSame([2, 7, 7], [$state->foundCount(), $state->foundBytes(), $state->unrecognizedCount()]);
        self::assertInstanceOf(Chronos::class, $state->checkedAt());
        self::assertLessThan(60, $state->checkedAt()->diffInSeconds(Chronos::now('UTC')));

        self::assertSame(['both', 'new'], array_column($this->repository()->orphans($runId, 10), 'storage_key'));
        self::assertSame(0, $this->repository()->countOrphans($previousRunId));
        self::assertSame(2, $this->database()->select()->from('storage_orphans')->count());
    }

    #[Test]
    public function anotherRunOrStatusChangesNothing(): void
    {
        $runId  = $this->readyRun([$this->orphan('a', 10)]);
        $before = $this->state();
        $other  = $this->uuid();

        self::assertFalse($this->repository()->completeCheck($runId, [], 0));
        self::assertFalse($this->repository()->failCheck($runId));
        self::assertFalse($this->repository()->settleCleanup($runId, ['a'], [], []));
        self::assertFalse($this->repository()->completeCleanup($runId));
        self::assertFalse($this->repository()->startCleanup($other, $this->neverEnqueue()));
        self::assertEquals($before, $this->state());

        self::assertTrue($this->repository()->startCleanup($runId, static fn (): string => 'cleanup-job'));
        self::assertFalse($this->repository()->startCleanup($runId, $this->neverEnqueue()));
        self::assertFalse($this->repository()->settleCleanup($other, ['a'], [], []));
        self::assertFalse($this->repository()->completeCleanup($other));
        self::assertSame(StorageMaintenance::STATUS_CLEANING, $this->state()->status());
        self::assertSame(1, $this->repository()->countOrphans($runId));

        $checking = $this->uuid();
        self::assertTrue($this->repository()->startCheck($this->state(), $checking, static fn (): string => 'job'));
        self::assertFalse($this->repository()->completeCheck($runId, [], 0));
        self::assertFalse($this->repository()->failCheck($runId));
        self::assertSame(StorageMaintenance::STATUS_CHECKING, $this->state()->status());
        self::assertSame(1, $this->repository()->countOrphans($runId));
    }

    #[Test]
    public function aFailedInsertKeepsThePreviousListAndTheCheckRunning(): void
    {
        $previousRunId = $this->readyRun([$this->orphan('old', 10)]);
        $runId         = $this->uuid();
        $this->repository()->startCheck($this->state(), $runId, static fn (): string => 'job');

        try {
            $this->repository()->completeCheck($runId, [$this->orphan('twice', 1), $this->orphan('twice', 1)], 0);
            self::fail('A duplicate path has to be rejected.');
        } catch (StatementException) {
        }

        self::assertSame(StorageMaintenance::STATUS_CHECKING, $this->state()->status());
        self::assertSame(1, $this->repository()->countOrphans($previousRunId));
    }

    #[Test]
    public function aFailedCheckDropsTheList(): void
    {
        $this->readyRun([$this->orphan('a', 10)]);
        $runId = $this->uuid();
        $this->repository()->startCheck($this->state(), $runId, static fn (): string => 'job');

        self::assertTrue($this->repository()->failCheck($runId));

        self::assertSame(StorageMaintenance::STATUS_FAILED, $this->state()->status());
        self::assertSame('job', $this->state()->jobId());
        self::assertSame(0, $this->database()->select()->from('storage_orphans')->count());
        self::assertFalse($this->repository()->startCleanup($runId, $this->neverEnqueue()));
    }

    #[Test]
    public function itSettlesBatchesUntilTheListIsEmpty(): void
    {
        $runId = $this->readyRun([
            $this->orphan('a', 3_000_000_000),
            $this->orphan('b', 2_000_000_000),
            $this->orphan('c', 5),
            $this->orphan('d', 7),
            $this->orphan('e', 11),
        ]);
        $repository = $this->repository();
        $repository->startCleanup($runId, static fn (): string => 'cleanup-job');

        self::assertSame(['a', 'b', 'c'], array_column($repository->orphans($runId, 3), 'storage_key'));
        self::assertTrue($repository->settleCleanup($runId, ['a', 'b'], ['c'], []));
        // The same batch once more, as after a restarted job.
        self::assertTrue($repository->settleCleanup($runId, ['a', 'b'], ['c'], []));
        self::assertSame(2, $repository->countOrphans($runId));
        self::assertFalse($repository->completeCleanup($runId));
        self::assertTrue($repository->settleCleanup($runId, ['d'], [], ['e']));
        self::assertSame([], $repository->orphans($runId, 3));
        self::assertTrue($repository->completeCleanup($runId));

        $state = $this->state();
        self::assertSame($runId, $state->runId());
        self::assertSame('cleanup-job', $state->jobId());
        self::assertSame(StorageMaintenance::STATUS_CLEANED, $state->status());
        self::assertSame([3, 5_000_000_007], [$state->deletedCount(), $state->deletedBytes()]);
        self::assertSame([1, 1], [$state->keptCount(), $state->failedCount()]);
        self::assertSame([5, 5_000_000_023], [$state->foundCount(), $state->foundBytes()]);
        self::assertInstanceOf(Chronos::class, $state->cleanedAt());
    }

    #[Test]
    public function aBatchSettledOnTwoConnectionsIsCountedOnce(): void
    {
        $runId = $this->readyRun([$this->orphan('a', 10), $this->orphan('b', 20), $this->orphan('c', 30)]);
        $this->repository()->startCleanup($runId, static fn (): string => 'cleanup-job');
        $repository = $this->repository();
        $database   = $this->database();

        // A second container has its own connection.
        $this->rebuildContainer();
        $otherRepository = $this->repository();
        $this->database()->execute("SET lock_timeout = '100ms'");

        $database->transaction(static function() use ($repository, $otherRepository, $runId): void {
            self::assertTrue($repository->settleCleanup($runId, ['a', 'b'], [], []));

            $blocked = false;

            try {
                $otherRepository->settleCleanup($runId, ['a'], [], ['b']);
            } catch (StatementException $exception) {
                self::assertStringContainsString('lock timeout', $exception->getMessage());
                $blocked = true;
            }

            self::assertTrue($blocked);
        });

        self::assertTrue($otherRepository->settleCleanup($runId, ['a'], [], ['b']));

        $state = $otherRepository->current();
        self::assertSame([2, 30, 0], [$state?->deletedCount(), $state?->deletedBytes(), $state?->failedCount()]);
        self::assertSame(['c'], array_column($otherRepository->orphans($runId, 10), 'storage_key'));
    }

    #[Test]
    public function itTotalsOrphansByOrganizationAndPackage(): void
    {
        $runId = $this->readyRun([
            $this->orphan('a1', 1_500_000_000),
            $this->orphan('a2', 1_500_000_000),
            $this->orphan('a3', 5, self::ORG_A, 'acme/small'),
            $this->orphan('b1', 4_000_000_000, self::ORG_B),
        ]);
        $repository = $this->repository();

        $orgA = [
            'organization_id' => self::ORG_A,
            'count'           => 3,
            'bytes'           => 3_000_000_005,
        ];
        $orgB = [
            'organization_id' => self::ORG_B,
            'count'           => 1,
            'bytes'           => 4_000_000_000,
        ];
        self::assertSame(2, $repository->countOrganizations($runId));
        self::assertSame([$orgB, $orgA], $repository->organizationTotals($runId, 20));
        self::assertSame([$orgA], $repository->organizationTotals($runId, 1, 1));
        self::assertSame([
            [
                'organization_id' => self::ORG_A,
                'package_name'    => 'acme/demo',
                'count'           => 2,
                'bytes'           => 3_000_000_000,
            ],
            [
                'organization_id' => self::ORG_A,
                'package_name'    => 'acme/small',
                'count'           => 1,
                'bytes'           => 5,
            ],
        ], $repository->packageTotals($runId, [self::ORG_A]));
        self::assertSame([], $repository->packageTotals($runId, []));
        self::assertSame([], $repository->organizationTotals($this->uuid(), 20));
        self::assertSame(0, $repository->countOrganizations($this->uuid()));
    }

    #[Test]
    public function itStoresAListLongerThanTheParameterLimit(): void
    {
        $orphans = [];
        for ($i = 0; $i < 14_000; ++$i) {
            $orphans[] = $this->orphan(sprintf('file-%05d', $i), 1);
        }

        $runId = $this->readyRun($orphans);

        self::assertSame(14_000, $this->state()->foundCount());
        self::assertSame(14_000, $this->repository()->countOrphans($runId));
    }

    /**
     * @param list<array{storage_key: string, organization_id: string, package_name: string, size: int}> $orphans
     */
    private function readyRun(array $orphans, int $unrecognizedCount = 0): string
    {
        $runId      = $this->uuid();
        $repository = $this->repository();
        self::assertTrue($repository->startCheck($repository->current(), $runId, static fn (): string => 'check-job'));
        self::assertTrue($repository->completeCheck($runId, $orphans, $unrecognizedCount));

        return $runId;
    }

    /**
     * @return array{storage_key: string, organization_id: string, package_name: string, size: int}
     */
    private function orphan(string $key, int $size, string $organizationId = self::ORG_A, string $packageName = 'acme/demo'): array
    {
        return [
            'storage_key'     => $key,
            'organization_id' => $organizationId,
            'package_name'    => $packageName,
            'size'            => $size,
        ];
    }

    /** @return callable(): string */
    private function neverEnqueue(): callable
    {
        return static fn (): string => self::fail('A refused start must not enqueue a job.');
    }

    private function state(): StorageMaintenance
    {
        return $this->repository()->current() ?? self::fail('The state row is missing.');
    }

    private function repository(): StorageMaintenanceRepositoryInterface
    {
        $repository = $this->getService(StorageMaintenanceRepositoryInterface::class);
        self::assertInstanceOf(StorageMaintenanceRepositoryInterface::class, $repository);

        return $repository;
    }

    private function jobs(): JobApiFacadeInterface
    {
        $jobs = $this->getService(JobApiFacadeInterface::class);
        self::assertInstanceOf(JobApiFacadeInterface::class, $jobs);

        return $jobs;
    }

    private function database(): DatabaseInterface
    {
        $provider = $this->getService('dbal');
        self::assertInstanceOf(DatabaseProviderInterface::class, $provider);

        return $provider->database();
    }

    private function uuid(): string
    {
        return Uuid::uuid7()->toString();
    }
}
