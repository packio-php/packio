<?php

declare(strict_types=1);

namespace PackioTest\Unit\Worker\Domain\Entity;

use Cake\Chronos\Chronos;
use Packio\Worker\Domain\Entity\Job;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Job::class)]
final class JobTest extends TestCase
{
    #[Test]
    #[DataProvider('deferSecondsProvider')]
    public function deferForSchedulesTheJobWithClampedDelayAndRefundsTheAttempt(int $seconds, int $expected): void
    {
        $job = Job::schedule('org-1', 'test.defer', []);
        $job->markRunning('worker-1');

        $job->deferFor($seconds);

        self::assertSame(Job::STATUS_PENDING, $job->status());
        self::assertNull($job->workerId());
        self::assertNull($job->startedAt());
        self::assertNull($job->errorMessage());
        self::assertSame(0, $job->attemptCount());
        self::assertEqualsWithDelta(Chronos::now()->getTimestamp() + $expected, $job->scheduledAt()?->getTimestamp(), 2);
    }

    /** @return iterable<string, array{int, int}> */
    public static function deferSecondsProvider(): iterable
    {
        yield 'zero is raised to the minimum' => [0, 1];

        yield 'in range is kept' => [90, 90];

        yield 'above the maximum is capped' => [99999, 3600];
    }

    #[Test]
    public function deferForNeverMakesTheAttemptCountNegative(): void
    {
        $job = Job::schedule('org-1', 'test.defer', []);

        $job->deferFor(5);

        self::assertSame(0, $job->attemptCount());
    }
}
