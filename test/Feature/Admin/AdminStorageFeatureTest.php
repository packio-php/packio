<?php

declare(strict_types=1);

namespace PackioTest\Feature\Admin;

use Cake\Chronos\Chronos;
use FilesystemIterator;
use Packio\Audit\Api\AuditApiFacadeInterface;
use Packio\Identity\Api\IdentityApiFacadeInterface;
use Packio\Organization\Api\OrganizationApiFacadeInterface;
use Packio\Registry\Application\Port\JobSchedulerPort;
use Packio\Registry\Application\Storage\ArchiveObjectMetadata;
use Packio\Registry\Application\Storage\PackageArchiveKeyGenerator;
use Packio\Registry\Application\Storage\PackageArchiveStorageInterface;
use Packio\Registry\Infrastructure\Storage\LocalPackageArchiveStorage;
use Packio\Release\Api\ReleaseApiFacadeInterface;
use Packio\Release\Domain\Entity\Release;
use Packio\Release\Domain\Repository\ReleaseRepositoryInterface;
use Packio\Shared\Api\Dto\UserDto;
use Packio\Worker\Api\JobApiFacadeInterface;
use Packio\Worker\Application\JobProcessor;
use Packio\Worker\Domain\Entity\Job;
use Packio\Worker\Domain\Repository\JobRepositoryInterface;
use PackioTest\Support\Base\FeatureTestCase;
use PackioTest\Support\Builder\ReleaseBuilder;
use PackioTest\Support\Http\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

use function array_column;
use function bin2hex;
use function is_dir;
use function ksort;
use function md5_file;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sprintf;
use function sys_get_temp_dir;
use function touch;
use function unlink;

final class AdminStorageFeatureTest extends FeatureTestCase
{
    private const string PASSWORD = 'Password1!';

    private const string DELETED_ORGANIZATION_ID = '0190a5d0-0000-7000-8000-00000000000d';

    private const string UNKNOWN_RUN_ID = '0190a5d0-0000-7000-8000-0000000000ff';

    private const array INERTIA = [
        'Accept'    => 'application/json',
        'X-Inertia' => 'true',
    ];

    private string $archiveRoot = '';

    private LocalPackageArchiveStorage $storage;

    protected function setUp(): void
    {
        // Never the developer's own archive directory.
        $this->archiveRoot = sys_get_temp_dir() . '/packio-admin-storage-' . bin2hex(random_bytes(8));
        mkdir($this->archiveRoot);
        $this->storage          = new LocalPackageArchiveStorage($this->archiveRoot);
        $this->serviceOverrides = [
            PackageArchiveStorageInterface::class => $this->storage,
        ];

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach ($this->entries() as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($this->archiveRoot);
    }

    #[Test]
    public function itForbidsNonAdmins(): void
    {
        $this->logIn($this->createUser('storage-member', ['user'])->email);

        $this->get('/admin/storage')->assertStatus(403);
        $this->withCsrf()->post('/admin/storage/check')->assertStatus(403);
        $this->withCsrf()->post('/admin/storage/cleanup', [
            'run_id' => self::UNKNOWN_RUN_ID,
        ])->assertStatus(403);
    }

    #[Test]
    public function itShowsThatStorageWasNeverChecked(): void
    {
        $this->logIn($this->createUser('storage-admin')->email);

        $testResponse = $this->get('/admin/storage', self::INERTIA);
        $testResponse->assertStatus(200)->assertInertiaComponent('Admin/Storage');

        self::assertSame([
            'status'             => 'never',
            'run_id'             => null,
            'job_id'             => null,
            'checked_at'         => null,
            'cleaned_at'         => null,
            'found'              => [
                'count' => 0,
                'bytes' => 0,
            ],
            'deleted'            => [
                'count' => 0,
                'bytes' => 0,
            ],
            'unrecognized_count' => 0,
            'kept_count'         => 0,
            'failed_count'       => 0,
            'remaining_count'    => 0,
            'organizations'      => [],
            'pagination'         => [
                'total'              => 0,
                'current_page'       => 1,
                'per_page'           => 20,
                'last_page'          => 1,
                'has_more_pages'     => false,
                'has_previous_pages' => false,
                'from'               => 0,
                'to'                 => 0,
            ],
        ], $testResponse->json()['props']['storage'] ?? null);
    }

    #[Test]
    public function itChecksStorageInTheBackgroundAndReportsOrphans(): void
    {
        $userDto = $this->createUser('storage-admin');

        /** @var OrganizationApiFacadeInterface $organizations */
        $organizations = $this->getService(OrganizationApiFacadeInterface::class);
        $live          = $organizations->registerOrganization('Live Storage Org', $userDto->id);
        $deleting      = $organizations->registerOrganization('Deleting Storage Org', $userDto->id);
        $organizations->deleteOrganizationWithOutcome($deleting->id, $userDto->id);

        $this->putOldArchive($live->id, 'archive');
        $this->putOldArchive($deleting->id, 'archive of a deleting organization');
        $this->putOldArchive(self::DELETED_ORGANIZATION_ID, 'a bigger orphaned archive');
        $before = $this->snapshot();

        $this->logIn($userDto->email);
        $this->withCsrf()->post('/admin/storage/check')->assertRedirect('/admin/storage');
        self::assertSame('Storage check started.', $this->notification('success'));

        $checking = $this->storageProp();
        self::assertSame('checking', $checking['status']);
        $runId = $checking['run_id'];

        self::assertSame([[[
            'admin_user_id' => $userDto->id,
            'run_id'        => $runId,
        ], $userDto->id]], $this->events('storage.check.started_by_admin'));

        $this->withCsrf()->post('/admin/storage/check')->assertRedirect('/admin/storage');
        $toast = $this->get('/admin/storage', self::INERTIA)->json()['flash']['toasts'][0] ?? null;
        self::assertSame('info', $toast['type'] ?? null);
        self::assertSame('A storage operation is already running.', $toast['message'] ?? null);

        $this->runJob((string) $checking['job_id']);

        $report = $this->storageProp();
        self::assertSame('ready', $report['status']);
        self::assertSame($runId, $report['run_id']);
        self::assertNotNull($report['checked_at']);
        self::assertSame([
            'count' => 2,
            'bytes' => 32,
        ], $report['found']);
        self::assertSame(2, $report['remaining_count']);
        self::assertSame(2, $report['pagination']['total']);
        self::assertSame([self::DELETED_ORGANIZATION_ID, $live->id], array_column($report['organizations'], 'id'));
        self::assertSame(['Deleted organization', 'Live Storage Org'], array_column($report['organizations'], 'name'));
        self::assertSame([true, false], array_column($report['organizations'], 'deleted'));
        self::assertSame([
            [
                'name'  => 'acme/lib',
                'count' => 1,
                'bytes' => 7,
            ],
        ], $report['organizations'][1]['packages']);
        self::assertSame($before, $this->snapshot());
    }

    #[Test]
    public function itDeletesConfirmedOrphansAndKeepsLiveAndHiddenVersions(): void
    {
        $userDto = $this->createUser('storage-admin');
        $orgId   = $this->registerOrganization('Cleanup Storage Org', $userDto->id);

        $this->publish($orgId, '1.0.0');
        $this->publish($orgId, '2.0.0', active: false);
        $live   = $this->putOldArchive($orgId, 'live archive', '1.0.0');
        $hidden = $this->putOldArchive($orgId, 'hidden archive', '2.0.0');
        $orphan = $this->putOldArchive($orgId, 'orphan', '3.0.0');

        $this->logIn($userDto->email);
        $runId = $this->checkStorage();

        $report = $this->storageProp();
        self::assertSame('ready', $report['status']);
        self::assertSame([
            'count' => 1,
            'bytes' => 6,
        ], $report['found']);

        $this->cleanUp($runId)->assertRedirect('/admin/storage');
        self::assertSame('Storage cleanup started.', $this->notification('success'));
        $cleaning = $this->storageProp();
        self::assertSame('cleaning', $cleaning['status']);

        $this->cleanUp($runId)->assertRedirect('/admin/storage');
        $toast = $this->get('/admin/storage', self::INERTIA)->json()['flash']['toasts'][0] ?? null;
        self::assertSame('info', $toast['type'] ?? null);
        self::assertSame('A storage operation is already running.', $toast['message'] ?? null);

        $this->runJob((string) $cleaning['job_id']);

        $cleaned = $this->storageProp();
        self::assertSame('cleaned', $cleaned['status']);
        self::assertSame([
            'count' => 1,
            'bytes' => 6,
        ], $cleaned['deleted']);
        self::assertSame(0, $cleaned['failed_count']);
        self::assertFalse($this->storage->exists($orphan));
        self::assertTrue($this->storage->exists($live));
        self::assertTrue($this->storage->exists($hidden));

        self::assertSame([[[
            'admin_user_id' => $userDto->id,
            'run_id'        => $runId,
            'found_count'   => 1,
            'found_bytes'   => 6,
        ], $userDto->id]], $this->events('storage.cleanup.started_by_admin'));
        $completed = $this->events('storage.cleanup.completed');
        self::assertCount(1, $completed);
        self::assertEquals([
            'run_id'        => $runId,
            'deleted_count' => 1,
            'deleted_bytes' => 6,
            'kept_count'    => 0,
            'failed_count'  => 0,
        ], $completed[0][0]);

        $this->assertRefused($runId);
    }

    #[Test]
    public function itRefusesACleanupWithoutAMatchingFreshReport(): void
    {
        $userDto = $this->createUser('storage-admin');
        $this->logIn($userDto->email);

        // Never checked, then not a run id at all.
        $this->assertRefused(self::UNKNOWN_RUN_ID);
        $this->assertRefused('not-a-uuid');

        // Nothing found.
        $this->assertRefused($this->checkStorage());

        $orphan = $this->putOldArchive(self::DELETED_ORGANIZATION_ID, 'orphan');

        // Checked more than 24 hours ago.
        Chronos::setTestNow(Chronos::now()->subHours(25));

        try {
            $expiredRunId = $this->checkStorage();
        } finally {
            Chronos::setTestNow();
        }

        self::assertSame('expired', $this->storageProp()['status']);
        $this->assertRefused($expiredRunId);

        // A report of another run.
        $this->checkStorage();
        self::assertSame('ready', $this->storageProp()['status']);
        $this->assertRefused($expiredRunId);

        self::assertTrue($this->storage->exists($orphan));
        self::assertSame([], $this->events('storage.cleanup.started_by_admin'));
    }

    #[Test]
    public function itReportsThatTheCleanupCouldNotBeQueued(): void
    {
        $userDto = $this->createUser('storage-admin');
        $this->logIn($userDto->email);
        $orphan = $this->putOldArchive(self::DELETED_ORGANIZATION_ID, 'orphan');
        $runId  = $this->checkStorage();

        $scheduler = $this->createStub(JobSchedulerPort::class);
        $scheduler->method('enqueue')->willThrowException(new RuntimeException('Queue is down.'));
        $this->serviceOverrides[JobSchedulerPort::class] = $scheduler;
        $this->rebuildApplication();

        $this->cleanUp($runId)->assertRedirect('/admin/storage');

        self::assertSame('Unable to start the storage cleanup.', $this->notification('error'));
        self::assertSame('ready', $this->storageProp()['status']);
        self::assertTrue($this->storage->exists($orphan));
        self::assertSame([], $this->events('storage.cleanup.started_by_admin'));
    }

    #[Test]
    public function itPaginatesTheOrganizationsOfAReport(): void
    {
        $this->logIn($this->createUser('storage-admin')->email);
        for ($i = 0; $i < 21; ++$i) {
            $this->putOldArchive(sprintf('0190a5d0-0000-7000-8000-%012d', $i), 'orphan');
        }

        $this->checkStorage();

        $secondPage = $this->get('/admin/storage?page=2', self::INERTIA)->assertStatus(200)->json()['props']['storage'];
        self::assertSame(2, $secondPage['pagination']['current_page']);
        self::assertCount(1, $secondPage['organizations']);
    }

    #[Test]
    public function itStartsANewCheckAfterAnInterruptedOne(): void
    {
        $this->logIn($this->createUser('storage-admin')->email);
        $this->withCsrf()->post('/admin/storage/check');
        $interrupted = $this->storageProp();

        /** @var JobApiFacadeInterface $jobs */
        $jobs = $this->getService(JobApiFacadeInterface::class);
        self::assertTrue($jobs->cancel((string) $interrupted['job_id'], 'system:storage'));
        self::assertSame('interrupted', $this->storageProp()['status']);

        $this->withCsrf()->post('/admin/storage/check')->assertRedirect('/admin/storage');

        $restarted = $this->storageProp();
        self::assertSame('checking', $restarted['status']);
        self::assertNotSame($interrupted['run_id'], $restarted['run_id']);
    }

    #[Test]
    public function itReportsThatTheCheckCouldNotBeQueued(): void
    {
        $scheduler = $this->createStub(JobSchedulerPort::class);
        $scheduler->method('enqueue')->willThrowException(new RuntimeException('Queue is down.'));
        $this->serviceOverrides[JobSchedulerPort::class] = $scheduler;
        $this->rebuildApplication();
        $this->logIn($this->createUser('storage-admin')->email);

        $this->withCsrf()->post('/admin/storage/check')->assertRedirect('/admin/storage');

        self::assertSame('Unable to start the storage check.', $this->notification('error'));
        self::assertSame('never', $this->storageProp()['status']);
    }

    /** @param list<string> $roles */
    private function createUser(string $prefix, array $roles = ['admin']): UserDto
    {
        /** @var IdentityApiFacadeInterface $identity */
        $identity = $this->getService(IdentityApiFacadeInterface::class);
        $userDto  = $identity->createUser(
            $prefix . '-' . bin2hex(random_bytes(6)) . '@example.test',
            'Storage User',
            self::PASSWORD,
            $roles,
        );
        $identity->markUserEmailAsVerified($userDto->id);

        return $userDto;
    }

    private function logIn(string $email): void
    {
        $this->withCsrf()->post('/auth/login', [
            'email'    => $email,
            'password' => self::PASSWORD,
        ])->assertRedirect('/organizations');
    }

    private function notification(string $type): ?string
    {
        return $this->get('/admin/storage', self::INERTIA)->json()['flash'][$type] ?? null;
    }

    /** @return array<string, mixed> */
    private function storageProp(): array
    {
        return $this->get('/admin/storage', self::INERTIA)->assertStatus(200)->json()['props']['storage'];
    }

    private function runJob(string $jobId): void
    {
        /** @var JobRepositoryInterface $jobs */
        $jobs = $this->getService(JobRepositoryInterface::class);
        $job  = $jobs->findById($jobId);
        self::assertInstanceOf(Job::class, $job);

        /** @var JobProcessor $jobProcessor */
        $jobProcessor = $this->getService(JobProcessor::class);
        $job->markRunning('test');
        $jobs->save($job);
        $jobProcessor->process($job);
    }

    /** Starts a check, runs its job and returns the run id. */
    private function checkStorage(): string
    {
        $this->withCsrf()->post('/admin/storage/check')->assertRedirect('/admin/storage');
        $checking = $this->storageProp();
        self::assertSame('checking', $checking['status']);
        $this->runJob((string) $checking['job_id']);

        return (string) $checking['run_id'];
    }

    private function cleanUp(string $runId): TestResponse
    {
        return $this->withCsrf()->post('/admin/storage/cleanup', [
            'run_id' => $runId,
        ]);
    }

    private function assertRefused(string $runId): void
    {
        $before = $this->snapshot();

        $this->cleanUp($runId)->assertRedirect('/admin/storage');

        self::assertSame('Run a new storage check first.', $this->notification('error'));
        self::assertNotSame('cleaning', $this->storageProp()['status']);
        self::assertSame($before, $this->snapshot());
    }

    /** @return list<array{array<string, mixed>, null|string}> context and actor of every such event */
    private function events(string $event): array
    {
        /** @var AuditApiFacadeInterface $audit */
        $audit  = $this->getService(AuditApiFacadeInterface::class);
        $events = [];
        foreach ($audit->recent(50) as $entry) {
            if ($event === $entry->event) {
                $events[] = [$entry->context, $entry->actorId];
            }
        }

        return $events;
    }

    private function registerOrganization(string $name, string $ownerId): string
    {
        /** @var OrganizationApiFacadeInterface $organizations */
        $organizations = $this->getService(OrganizationApiFacadeInterface::class);

        return $organizations->registerOrganization($name, $ownerId)->id;
    }

    private function publish(string $organizationId, string $version, bool $active = true): void
    {
        /** @var ReleaseApiFacadeInterface $releaseFacade */
        $releaseFacade = $this->getService(ReleaseApiFacadeInterface::class);
        $releaseFacade->publish(ReleaseBuilder::make([
            'packageName'    => 'acme/lib',
            'version'        => $version,
            'reference'      => 'ref',
            'organizationId' => $organizationId,
            'dist'           => [],
        ]));

        if ($active) {
            return;
        }

        /** @var ReleaseRepositoryInterface $releases */
        $releases = $this->getService(ReleaseRepositoryInterface::class);
        $release  = $releases->findByPackageAndVersion('acme/lib', $version, $organizationId);
        self::assertInstanceOf(Release::class, $release);
        $release->deactivate();
        $releases->save($release);
    }

    private function putOldArchive(string $organizationId, string $content, string $version = '1.0.0'): string
    {
        self::assertSame($this->storage, $this->getService(PackageArchiveStorageInterface::class));

        /** @var PackageArchiveKeyGenerator $keys */
        $keys = $this->getService(PackageArchiveKeyGenerator::class);
        $key  = $keys->key($organizationId, 'acme/lib', $version, 'ref');
        $this->storage->put($key, $content, new ArchiveObjectMetadata());
        touch($this->archiveRoot . '/' . $key, Chronos::now()->subDays(5)->getTimestamp());

        return $key;
    }

    /** @return RecursiveIteratorIterator<RecursiveDirectoryIterator> */
    private function entries(): RecursiveIteratorIterator
    {
        self::assertTrue(is_dir($this->archiveRoot));

        return new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->archiveRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
    }

    /** @return array<string, string> */
    private function snapshot(): array
    {
        $files = [];
        foreach ($this->entries() as $entry) {
            if ($entry->isFile()) {
                $files[$entry->getPathname()] = md5_file($entry->getPathname()) . ':' . $entry->getMTime();
            }
        }

        ksort($files);

        return $files;
    }
}
