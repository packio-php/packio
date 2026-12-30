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
use Packio\Shared\Api\Dto\UserDto;
use Packio\Worker\Api\JobApiFacadeInterface;
use Packio\Worker\Application\JobProcessor;
use Packio\Worker\Domain\Entity\Job;
use Packio\Worker\Domain\Repository\JobRepositoryInterface;
use PackioTest\Support\Base\FeatureTestCase;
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
use function sys_get_temp_dir;
use function touch;
use function unlink;

final class AdminStorageFeatureTest extends FeatureTestCase
{
    private const string PASSWORD = 'Password1!';

    private const string DELETED_ORGANIZATION_ID = '0190a5d0-0000-7000-8000-00000000000d';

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

        /** @var AuditApiFacadeInterface $audit */
        $audit   = $this->getService(AuditApiFacadeInterface::class);
        $started = [];
        foreach ($audit->recent() as $entry) {
            if ('storage.check.started_by_admin' === $entry->event) {
                $started[] = [$entry->context, $entry->actorId];
            }
        }

        self::assertSame([[[
            'admin_user_id' => $userDto->id,
            'run_id'        => $runId,
        ], $userDto->id]], $started);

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
        $jobProcessor->process($job);
    }

    private function putOldArchive(string $organizationId, string $content): void
    {
        self::assertSame($this->storage, $this->getService(PackageArchiveStorageInterface::class));

        /** @var PackageArchiveKeyGenerator $keys */
        $keys = $this->getService(PackageArchiveKeyGenerator::class);
        $key  = $keys->key($organizationId, 'acme/lib', '1.0.0', 'ref');
        $this->storage->put($key, $content, new ArchiveObjectMetadata());
        touch($this->archiveRoot . '/' . $key, Chronos::now()->subDays(2)->getTimestamp());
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
