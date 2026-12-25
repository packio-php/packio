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
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OrganizationDeleteJobHandlerTest extends TestCase
{
    #[Test]
    public function finalizeIsDeferredWhileCleanupJobsAreUnfinished(): void
    {
        $organizations = $this->createStub(OrganizationRepositoryInterface::class);
        $organizations->method('isDeletionRunCurrent')->willReturn(true);
        $organizations->method('findById')->willReturn(Organization::register('acme', 'Acme'));

        $jobStatus = $this->createStub(OrganizationDeletionJobStatusPort::class);
        $jobStatus->method('runningOrPendingCleanupJobs')->willReturn([[
            'id' => 'job-1',
        ]]);

        $handler = new OrganizationDeleteJobHandler(new OrganizationDeletionService(
            $organizations,
            $this->createStub(OrganizationInvitationRepositoryInterface::class),
            $this->createStub(OrganizationMemberRepositoryInterface::class),
            $this->createStub(IdentityServicePort::class),
            $this->createStub(SourceDeletionSchedulerPort::class),
            $this->createStub(PackageDeletionSchedulerPort::class),
            $this->createStub(OrganizationDeletionJobSchedulerPort::class),
            $jobStatus,
        ));

        $result = $handler->handle(
            [
                'organization_id' => 'org-1',
                'deletion_run_id' => 'run-1',
                'stage'           => 'finalize',
            ],
            $this->createStub(JobLoggerInterface::class),
        );

        self::assertSame(30, $result->deferSeconds());
    }
}
