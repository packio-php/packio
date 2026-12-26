<?php

declare(strict_types=1);

namespace PackioTest\Unit\Organization\Infrastructure\Adapter\Worker;

use Packio\Organization\Application\Command\OrganizationDeletionService;
use Packio\Organization\Application\Port\IdentityServicePort;
use Packio\Organization\Application\Port\OrganizationDeletionJobSchedulerPort;
use Packio\Organization\Application\Port\OrganizationDeletionJobStatusPort;
use Packio\Organization\Application\Port\PackageDeletionSchedulerPort;
use Packio\Organization\Application\Port\SourceDeletionSchedulerPort;
use Packio\Organization\Domain\Entity\Organization;
use Packio\Organization\Domain\Repository\OrganizationInvitationRepositoryInterface;
use Packio\Organization\Domain\Repository\OrganizationMemberRepositoryInterface;
use Packio\Organization\Domain\Repository\OrganizationRepositoryInterface;
use Packio\Organization\Infrastructure\Adapter\Worker\OrganizationDeleteJobHandler;
use Packio\Worker\Api\Job\JobLoggerInterface;
use Packio\Worker\Api\Job\JobResult;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OrganizationDeleteJobHandlerTest extends TestCase
{
    #[Test]
    public function finalizeIsDeferredWhileCleanupJobsAreUnfinished(): void
    {
        $jobStatus = $this->createStub(OrganizationDeletionJobStatusPort::class);
        $jobStatus->method('runningOrPendingCleanupJobs')->willReturn([[
            'id' => 'job-1',
        ]]);

        self::assertSame(30, $this->finalize($jobStatus, $this->createStub(SourceDeletionSchedulerPort::class))->deferSeconds());
    }

    #[Test]
    public function finalizeIsDeferredWhenASourceIsDeletedWhileItsJobsAreRead(): void
    {
        $sources = $this->createStub(SourceDeletionSchedulerPort::class);
        $sources->method('sourcesForOrganization')->willReturn([(object) [
            'id'             => 'source-1',
            'organizationId' => 'org-1',
        ]], []);

        self::assertSame(30, $this->finalize($this->createStub(OrganizationDeletionJobStatusPort::class), $sources)->deferSeconds());
    }

    private function finalize(
        OrganizationDeletionJobStatusPort $organizationDeletionJobStatusPort,
        SourceDeletionSchedulerPort $sourceDeletionSchedulerPort,
    ): JobResult {
        $organizations = $this->createStub(OrganizationRepositoryInterface::class);
        $organizations->method('isDeletionRunCurrent')->willReturn(true);
        $organizations->method('findById')->willReturn(Organization::register('acme', 'Acme'));

        $handler = new OrganizationDeleteJobHandler(new OrganizationDeletionService(
            $organizations,
            $this->createStub(OrganizationInvitationRepositoryInterface::class),
            $this->createStub(OrganizationMemberRepositoryInterface::class),
            $this->createStub(IdentityServicePort::class),
            $sourceDeletionSchedulerPort,
            $this->createStub(PackageDeletionSchedulerPort::class),
            $this->createStub(OrganizationDeletionJobSchedulerPort::class),
            $organizationDeletionJobStatusPort,
        ));

        return $handler->handle(
            [
                'organization_id' => 'org-1',
                'deletion_run_id' => 'run-1',
                'stage'           => 'finalize',
            ],
            $this->createStub(JobLoggerInterface::class),
        );
    }
}
