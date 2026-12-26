<?php

declare(strict_types=1);

namespace PackioTest\Integration\Source\Infrastructure\Persistence\Cycle;

use Cycle\Database\DatabaseInterface;
use Cycle\Database\DatabaseProviderInterface;
use Cycle\ORM\ORMInterface;
use Packio\Organization\Api\OrganizationApiFacadeInterface;
use Packio\Package\Domain\Entity\Package;
use Packio\Package\Domain\Repository\PackageRepositoryInterface;
use Packio\Publication\Application\Port\SynchronizerDependenciesPort;
use Packio\Release\Api\ReleaseApiFacadeInterface;
use Packio\Source\Api\Dto\SourceDto;
use Packio\Source\Api\Dto\SourceRegistrationRequestDto;
use Packio\Source\Api\Exception\SourceUnavailableException;
use Packio\Source\Api\SourceApiFacadeInterface;
use Packio\Source\Application\Service\SourceDeletionExecutionInterface;
use Packio\Source\Domain\Entity\Source;
use Packio\Source\Domain\Repository\SourceRepositoryInterface;
use PackioTest\Support\Base\ForkedChildProcess;
use PackioTest\Support\Base\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

use function array_map;
use function bin2hex;
use function fclose;
use function fgets;
use function function_exists;
use function fwrite;
use function hrtime;
use function pcntl_fork;
use function random_bytes;
use function stream_set_timeout;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;
use function usleep;

final class SourcePublicationGuardTest extends IntegrationTestCase
{
    use ForkedChildProcess;

    private const string PACKAGE = 'acme/guarded';

    #[Test]
    #[DataProvider('deletionStarts')]
    public function deletionWaitsForAStartedWriteAndRemovesWhatItPublished(bool $byOrganization): void
    {
        $source = $this->registerSource();

        [$pid, $socket, $errorPath] = $this->fork(function() use ($source, $byOrganization): string {
            $deletionRunId = $this->startDeletion($source, $byOrganization);
            $result        = $this->get(SourceDeletionExecutionInterface::class)->execute(
                $source->id,
                $source->organizationId,
                $deletionRunId,
                '',
                new NullLogger(),
            );

            return $result->outcome->value . ' ' . ($result->data['artifacts']['packages_deleted'] ?? '?');
        });

        $this->sourceApi()->publishForSource($source->id, $source->organizationId, function() use ($source, $socket): void {
            $this->port()->upsertPackage($this->packageData($source));
            $this->port()->publishRelease($this->releaseData($source), $source->id);
            $this->releaseChildAndWaitUntilItIsBlocked($socket);
        });

        self::assertSame('deleted 1', $this->readLine($socket));
        $this->assertChildExitedSuccessfully($pid, $errorPath);
        @unlink($errorPath);
        self::assertSame([0, 0, 0], $this->rowCounts($source));
    }

    /** @return iterable<string, array{bool}> */
    public static function deletionStarts(): iterable
    {
        yield 'source deletion' => [false];

        yield 'organization deletion' => [true];
    }

    #[Test]
    #[DataProvider('deletionStarts')]
    public function aWriteWaitingForAnUncommittedDeletionIsRefusedAndHoldsNoPackageLock(bool $byOrganization): void
    {
        $source = $this->registerSource();
        $this->port()->upsertPackage($this->packageData($source));

        [$pid, $socket, $errorPath] = $this->fork(function() use ($source): string {
            try {
                $this->port()->upsertPackage($this->packageData($source));

                return 'published';
            } catch (SourceUnavailableException) {
                return 'refused';
            }
        });

        $this->database()->transaction(function() use ($source, $socket, $byOrganization): void {
            $this->startDeletion($source, $byOrganization);
            $this->releaseChildAndWaitUntilItIsBlocked($socket);
            // Deadlocks if the waiting write already holds the package row.
            $this->database()->delete('packages')->where('organization_id', $source->organizationId)->run();
        });

        self::assertSame('refused', $this->readLine($socket));
        $this->assertChildExitedSuccessfully($pid, $errorPath);
        @unlink($errorPath);
        self::assertSame([1, 0, 0], $this->rowCounts($source));
    }

    #[Test]
    public function aWriteIsRefusedWithoutWaitingForARunningDeletionJob(): void
    {
        $source = $this->registerSource();
        $this->startDeletion($source, false);

        [$pid, $socket, $errorPath] = $this->fork(function() use ($source): string {
            try {
                $this->port()->upsertPackage($this->packageData($source));

                return 'published';
            } catch (SourceUnavailableException) {
                return 'refused';
            }
        });

        // The refusal has to arrive while this transaction still holds the row, as the deletion job does.
        $answer = $this->database()->transaction(function() use ($source, $socket): string {
            $this->database()->select('uuid')->from('sources')->where('uuid', $source->id)->forUpdate()->fetchAll();
            $this->readLine($socket);
            fwrite($socket, "\n");

            return $this->readLine($socket);
        });

        self::assertSame('refused', $answer);
        $this->assertChildExitedSuccessfully($pid, $errorPath);
        @unlink($errorPath);
    }

    #[Test]
    public function writesOfOneSourceDoNotWaitForEachOther(): void
    {
        $source = $this->registerSource();

        [$pid, $socket, $errorPath] = $this->fork(
            fn (): string => $this->sourceApi()->publishForSource($source->id, $source->organizationId, static fn (): string => 'published'),
        );

        // The other write has to finish while this transaction still holds its lock.
        $answer = $this->sourceApi()->publishForSource($source->id, $source->organizationId, function() use ($socket): string {
            $this->readLine($socket);
            fwrite($socket, "\n");

            return $this->readLine($socket);
        });

        self::assertSame('published', $answer);
        $this->assertChildExitedSuccessfully($pid, $errorPath);
        @unlink($errorPath);
    }

    #[Test]
    public function writesAreRefusedWhileDeletingAcceptedAfterCancellationAndRefusedOnceGone(): void
    {
        $source = $this->registerSource();
        $this->port()->upsertPackage($this->packageData($source));

        $this->sources()->initiateDeletion($source->id, $source->organizationId);
        $this->assertWritesAreRefused($source);

        $this->sourceApi()->cancelDeletingAsInactive($source->organizationId, $source->id);
        $this->port()->upsertPackage($this->packageData($source));
        $this->port()->publishRelease($this->releaseData($source), $source->id);
        self::assertSame([1, 1, 1], $this->rowCounts($source));

        foreach (['releases', 'packages', 'sources'] as $table) {
            $this->database()->delete($table)->where('organization_id', $source->organizationId)->run();
        }
        $this->assertWritesAreRefused($source);
        self::assertSame([0, 0, 0], $this->rowCounts($source));
    }

    #[Test]
    public function aSourceOfAnotherOrganizationIsRefused(): void
    {
        $source = $this->registerSource();

        $this->expectException(SourceUnavailableException::class);
        $this->sourceApi()->publishForSource($source->id, Uuid::uuid7()->toString(), static fn (): string => 'published');
    }

    #[Test]
    public function aRolledBackWriteLeavesNoStaleEntityButKeepsUnrelatedOnes(): void
    {
        $source = $this->registerSource();
        $this->port()->upsertPackage($this->packageData($source, 'stored'));
        $managedSource = $this->sources()->findById($source->id);
        self::assertInstanceOf(Source::class, $managedSource);

        try {
            $this->sourceApi()->publishForSource($source->id, $source->organizationId, function() use ($source): never {
                $this->port()->upsertPackage($this->packageData($source, 'rolled back'));
                $this->port()->publishRelease($this->releaseData($source), $source->id);

                throw new RuntimeException('write failed');
            });
        } catch (RuntimeException $exception) {
            self::assertSame('write failed', $exception->getMessage());
        }

        self::assertSame('stored', $this->port()->findPackageInOrganization($source->organizationId, self::PACKAGE)['description'] ?? null);
        self::assertNull($this->get(ReleaseApiFacadeInterface::class)->findRelease(self::PACKAGE, '1.0.0', $source->organizationId));
        // The worker still has to save its own job entity through this ORM.
        self::assertTrue($this->get(ORMInterface::class)->getHeap()->has($managedSource));
    }

    #[Test]
    public function lateUpdatesDoNotRecreateDeletedRows(): void
    {
        $source = $this->registerSource();
        $this->port()->upsertPackage($this->packageData($source));
        $managedSource  = $this->sources()->findById($source->id);
        $managedPackage = $this->get(PackageRepositoryInterface::class)->findByName(self::PACKAGE, $source->organizationId);
        self::assertInstanceOf(Source::class, $managedSource);
        self::assertInstanceOf(Package::class, $managedPackage);

        foreach (['packages', 'sources'] as $table) {
            $this->database()->delete($table)->where('organization_id', $source->organizationId)->run();
        }

        $managedSource->markSyncSucceeded();
        $this->sources()->save($managedSource);
        $managedPackage->updateReadmeHtml('<p>late</p>');
        $this->get(PackageRepositoryInterface::class)->save($managedPackage);

        self::assertSame([0, 0, 0], $this->rowCounts($source));
    }

    #[Test]
    public function aSyncStatusSavedFromAnOldCopyKeepsTheDeletion(): void
    {
        $source        = $this->registerSource();
        $managedSource = $this->sources()->findById($source->id);
        self::assertInstanceOf(Source::class, $managedSource);
        self::assertFalse($managedSource->isDeleting());

        $this->database()->update('sources')->values([
            'status'          => Source::STATUS_DELETING,
            'active'          => false,
            'deletion_run_id' => 'run-1',
        ])->where('uuid', $source->id)->run();
        $this->sourceApi()->markSyncFailed($source->id, 'provider failed');

        self::assertSame(
            [
                'status'           => 'deleting',
                'active'           => false,
                'deletion_run_id'  => 'run-1',
                'last_sync_status' => 'failed',
            ],
            $this->database()->select(['status', 'active', 'deletion_run_id', 'last_sync_status'])
                ->from('sources')->where('uuid', $source->id)->run()->fetch(),
        );
    }

    private function startDeletion(SourceDto $sourceDto, bool $byOrganization): string
    {
        if (! $byOrganization) {
            return (string) $this->sources()->initiateDeletion($sourceDto->id, $sourceDto->organizationId)->deletionRunId;
        }

        $deletionRunId = Uuid::uuid7()->toString();
        self::assertTrue($this->sources()->ensureDeletionRun($sourceDto->id, $sourceDto->organizationId, $deletionRunId));

        return $deletionRunId;
    }

    private function assertWritesAreRefused(SourceDto $sourceDto): void
    {
        $writes = [
            fn (): array => $this->port()->upsertPackage($this->packageData($sourceDto)),
            fn (): array => $this->port()->publishRelease($this->releaseData($sourceDto), $sourceDto->id),
        ];
        foreach ($writes as $write) {
            try {
                $write();
                self::fail('The write was accepted.');
            } catch (SourceUnavailableException) {
                self::assertSame(0, $this->database()->getDriver(DatabaseInterface::WRITE)->getTransactionLevel());
            }
        }
    }

    /**
     * The child reports its backend id, waits for a go-ahead and then answers with one line.
     *
     * @param callable(): string $work
     *
     * @return array{0: int, 1: resource, 2: string}
     */
    private function fork(callable $work): array
    {
        if (! function_exists('pcntl_fork')) {
            self::markTestSkipped('This test requires the pcntl extension.');
        }

        $errorPath = tempnam(sys_get_temp_dir(), 'packio-source-publication-guard-');
        self::assertIsString($errorPath);
        [$parentSocket, $childSocket] = $this->socketPair();
        $this->disconnectDatabaseBeforeFork();
        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid);

        if (0 === $pid) {
            try {
                fclose($parentSocket);
                $backendId = $this->database()->getDriver(DatabaseInterface::WRITE)->query('SELECT pg_backend_pid()')->fetchColumn();
                fwrite($childSocket, $backendId . "\n");
                fgets($childSocket);
                fwrite($childSocket, $work() . "\n");

                exit(0);
            } catch (Throwable $throwable) {
                $this->recordChildError($errorPath, $throwable);

                exit(1);
            }
        }

        fclose($childSocket);
        stream_set_timeout($parentSocket, 10);

        return [$pid, $parentSocket, $errorPath];
    }

    /** @param resource $socket */
    private function releaseChildAndWaitUntilItIsBlocked($socket): void
    {
        $childBackendId = (int) $this->readLine($socket);
        fwrite($socket, "\n");

        $driver   = $this->database()->getDriver(DatabaseInterface::WRITE);
        $deadline = hrtime(true) + 10_000_000_000;
        do {
            $blocked = $driver->query(
                'SELECT COUNT(*) FROM unnest(pg_blocking_pids(?)) AS blocker WHERE blocker = pg_backend_pid()',
                [$childBackendId],
            )->fetchColumn();
            if (0 < (int) $blocked) {
                return;
            }
            usleep(1_000);
        } while (hrtime(true) < $deadline);

        self::fail('The other connection did not wait for this transaction.');
    }

    /** @param resource $socket */
    private function readLine($socket): string
    {
        return trim((string) fgets($socket));
    }

    private function registerSource(): SourceDto
    {
        $organizationDto = $this->get(OrganizationApiFacadeInterface::class)->registerOrganization('publication-guard-' . bin2hex(random_bytes(6)));

        return $this->sourceApi()->registerSource(new SourceRegistrationRequestDto(
            provider: 'github',
            resource: 'https://github.com/acme/guarded-' . bin2hex(random_bytes(4)),
            organizationId: $organizationDto->id,
        ));
    }

    /** @return array<string, mixed> */
    private function packageData(SourceDto $sourceDto, string $description = ''): array
    {
        return [
            'name'           => self::PACKAGE,
            'description'    => $description,
            'sourceType'     => 'github',
            'sourceUrl'      => $sourceDto->url,
            'organizationId' => $sourceDto->organizationId,
            'sourceId'       => $sourceDto->id,
        ];
    }

    /** @return array<string, mixed> */
    private function releaseData(SourceDto $sourceDto): array
    {
        return [
            'packageName'    => self::PACKAGE,
            'version'        => '1.0.0',
            'reference'      => 'abc123',
            'composer'       => [
                'name' => self::PACKAGE,
            ],
            'organizationId' => $sourceDto->organizationId,
        ];
    }

    /** @return list<int> sources, packages and releases of the organization */
    private function rowCounts(SourceDto $sourceDto): array
    {
        return array_map(
            fn (string $table): int => $this->database()->select()->from($table)->where('organization_id', $sourceDto->organizationId)->count(),
            ['sources', 'packages', 'releases'],
        );
    }

    private function sourceApi(): SourceApiFacadeInterface
    {
        return $this->get(SourceApiFacadeInterface::class);
    }

    private function sources(): SourceRepositoryInterface
    {
        return $this->get(SourceRepositoryInterface::class);
    }

    private function port(): SynchronizerDependenciesPort
    {
        return $this->get(SynchronizerDependenciesPort::class);
    }

    private function database(): DatabaseInterface
    {
        $databaseProvider = $this->getService('dbal');
        self::assertInstanceOf(DatabaseProviderInterface::class, $databaseProvider);

        return $databaseProvider->database();
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function get(string $id): object
    {
        $service = $this->getService($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }
}
