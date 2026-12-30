<?php

declare(strict_types=1);

namespace PackioTest\Unit\Registry\Infrastructure\Adapter;

use Packio\Registry\Infrastructure\Adapter\WorkerJobSchedulerAdapter;
use Packio\Worker\Api\Dto\JobDto;
use Packio\Worker\Api\JobApiFacadeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(WorkerJobSchedulerAdapter::class)]
final class WorkerJobSchedulerAdapterTest extends TestCase
{
    #[Test]
    public function enqueueReturnsTheJobIdAndPassesMaxAttempts(): void
    {
        $facade = $this->createMock(JobApiFacadeInterface::class);
        $facade->expects(self::once())->method('enqueue')
            ->with('org-1', 'some.type', [
                'key' => 'value',
            ], 0, null, 1)
            ->willReturn($this->job('pending'))
        ;

        $jobId = new WorkerJobSchedulerAdapter($facade)->enqueue('org-1', 'some.type', [
            'key' => 'value',
        ], 1);

        self::assertSame('job-1', $jobId);
    }

    #[Test]
    #[DataProvider('statuses')]
    public function onlyPendingAndRunningJobsAreActive(?string $status, bool $expected): void
    {
        $facade = $this->createStub(JobApiFacadeInterface::class);
        $facade->method('findById')->willReturn(null === $status ? null : $this->job($status));

        self::assertSame($expected, new WorkerJobSchedulerAdapter($facade)->isActive('job-1'));
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function statuses(): iterable
    {
        yield 'pending, including retrying and deferred' => ['pending', true];

        yield 'running' => ['running', true];

        yield 'completed' => ['completed', false];

        yield 'failed' => ['failed', false];

        yield 'canceled' => ['canceled', false];

        yield 'held' => ['held', false];

        yield 'audited' => ['audited', false];

        yield 'missing' => [null, false];
    }

    private function job(string $status): JobDto
    {
        return new JobDto(
            id: 'job-1',
            organizationId: 'org-1',
            type: 'some.type',
            payload: [],
            idempotencyKey: null,
            status: $status,
            priority: 0,
            scheduledAt: '2026-01-01T00:00:00+00:00',
            startedAt: null,
            completedAt: null,
            attemptCount: 0,
            maxAttempts: 3,
            errorMessage: null,
            errorDetails: null,
            workerId: null,
            createdAt: '2026-01-01T00:00:00+00:00',
            durationSeconds: null,
        );
    }
}
