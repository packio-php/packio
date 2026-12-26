<?php

declare(strict_types=1);

namespace PackioTest\Integration\Audit\Infrastructure\Persistence\Cycle;

use Cake\Chronos\Chronos;
use Packio\Audit\Api\AuditApiFacadeInterface;
use Packio\Audit\Api\Dto\AuditEntryDto;
use Packio\Audit\Domain\Entity\AuditEntry;
use Packio\Audit\Domain\Repository\AuditRepositoryInterface;
use PackioTest\Support\Base\IntegrationTestCase;
use PHPUnit\Framework\Attributes\Test;

use function array_map;
use function usort;

final class AuditRepositoryRecentTest extends IntegrationTestCase
{
    // Far-future timestamps keep these entries ahead of anything else in the table.
    private const string T1 = '2090-01-01 10:00:00';

    private const string T2 = '2090-01-01 11:00:00';

    private const string T3 = '2090-01-01 12:00:00';

    #[Test]
    public function testRecentReturnsNewestEntriesAcrossOrganizations(): void
    {
        $repository = $this->repository();
        $repository->save($this->entry('t1', self::T1, 'org-a'));
        $repository->save($this->entry('t2', self::T2, 'org-b'));
        $repository->save($this->entry('t3', self::T3, 'org-a'));

        self::assertSame(['t3', 't2'], array_map(
            static fn (AuditEntry $auditEntry): string => $auditEntry->subjectId(),
            $repository->recent(2),
        ));
    }

    #[Test]
    public function testRecentBreaksTiesById(): void
    {
        $repository = $this->repository();
        $first      = $repository->save($this->entry('tie-1', self::T3, 'org-a'));
        $second     = $repository->save($this->entry('tie-2', self::T3, 'org-a'));

        $expected = [$first, $second];
        usort($expected, static fn (AuditEntry $a, AuditEntry $b): int => (string) $b->getIdentifier() <=> (string) $a->getIdentifier());

        self::assertSame(
            array_map(static fn (AuditEntry $auditEntry): string => (string) $auditEntry->getIdentifier(), $expected),
            array_map(static fn (AuditEntry $auditEntry): string => (string) $auditEntry->getIdentifier(), $repository->recent(2)),
        );
    }

    #[Test]
    public function testFacadeRecentExposesTheOrganizationId(): void
    {
        $this->repository()->save($this->entry('facade', '2091-01-01 00:00:00', 'org-facade'));

        $facade = $this->getService(AuditApiFacadeInterface::class);
        self::assertInstanceOf(AuditApiFacadeInterface::class, $facade);

        $entries = $facade->recent(1);
        self::assertSame('org-facade', $entries[0]->organizationId);
    }

    #[Test]
    public function testRecentByOrganizationAndEventSkipsForeignOtherAndOldEntries(): void
    {
        $repository = $this->repository();
        $repository->save($this->entry('too-old', self::T1, 'org-a'));
        $repository->save($this->entry('older', self::T2, 'org-a'));
        $repository->save($this->entry('newer', self::T3, 'org-a'));
        $repository->save($this->entry('foreign', self::T3, 'org-b'));
        $repository->save($this->entry('other-event', self::T3, 'org-a', 'test.audit.other'));

        $facade = $this->getService(AuditApiFacadeInterface::class);
        self::assertInstanceOf(AuditApiFacadeInterface::class, $facade);
        $subjects = static fn (string $since, int $limit): array => array_map(
            static fn (AuditEntryDto $auditEntryDto): string => $auditEntryDto->subjectId,
            // The offset checks that the boundary is compared as a moment, not as local time.
            $facade->recentByOrganizationAndEvent('org-a', 'test.audit.recent', new Chronos($since, 'UTC')->setTimezone('Asia/Tokyo'), $limit),
        );

        self::assertSame(['newer', 'older'], $subjects(self::T2, 20));
        self::assertSame(['newer'], $subjects(self::T2, 1));
    }

    private function repository(): AuditRepositoryInterface
    {
        $repository = $this->getService(AuditRepositoryInterface::class);
        self::assertInstanceOf(AuditRepositoryInterface::class, $repository);

        return $repository;
    }

    private function entry(string $subjectId, string $occurredAt, string $organizationId, string $event = 'test.audit.recent'): AuditEntry
    {
        return new AuditEntry(
            event: $event,
            occurredAt: new Chronos($occurredAt, 'UTC'),
            organizationId: $organizationId,
            subjectType: 'audit_recent_test',
            subjectId: $subjectId,
        );
    }
}
