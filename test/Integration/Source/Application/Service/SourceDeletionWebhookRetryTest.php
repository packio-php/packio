<?php

declare(strict_types=1);

namespace PackioTest\Integration\Source\Application\Service;

use const JSON_THROW_ON_ERROR;

use Cake\Chronos\Chronos;
use Closure;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\DatabaseProviderInterface;
use Cycle\ORM\ORMInterface;
use Packio\Audit\Api\AuditApiFacadeInterface;
use Packio\Audit\Api\Dto\AuditEntryDto;
use Packio\Package\Domain\Entity\Package;
use Packio\Package\Domain\Repository\PackageRepositoryInterface;
use Packio\Source\Application\Command\SourceCommandService;
use Packio\Source\Application\Dto\OAuthTokenData;
use Packio\Source\Application\Dto\SourceDeletionExecutionResult;
use Packio\Source\Application\Port\AuditRecorderPort;
use Packio\Source\Application\Port\OAuthProviderPort;
use Packio\Source\Application\Port\SourceDeleteArtifactsPort;
use Packio\Source\Application\Security\SourceOAuthAccountSecrets;
use Packio\Source\Application\Service\SecretResolverInterface;
use Packio\Source\Application\Service\SourceDeletionExecutionInterface;
use Packio\Source\Application\Service\SourceDeletionOutcome;
use Packio\Source\Application\Service\WebhookDeregistrationOutcome;
use Packio\Source\Application\Service\WebhookRegistrarInterface;
use Packio\Source\Application\Service\WebhookRegistrarRegistryInterface;
use Packio\Source\Domain\Entity\ProviderAuthorization;
use Packio\Source\Domain\Entity\Source;
use Packio\Source\Domain\Entity\SourceOAuthAccount;
use Packio\Source\Domain\Entity\SourceProviderInstance;
use Packio\Source\Domain\Repository\ProviderAuthorizationRepositoryInterface;
use Packio\Source\Domain\Repository\SourceOAuthAccountRepositoryInterface;
use Packio\Source\Domain\Repository\SourceProviderInstanceRepositoryInterface;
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
use function fclose;
use function fgets;
use function function_exists;
use function fwrite;
use function hrtime;
use function json_decode;
use function pcntl_fork;
use function stream_set_timeout;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function usleep;

final class SourceDeletionWebhookRetryTest extends IntegrationTestCase
{
    use ForkedChildProcess;

    private const string EVENT   = 'source.webhook.left_at_provider';
    private const string PACKAGE = 'acme/webhook-retry';

    private string $organizationId;

    /** @var Closure(Source): WebhookDeregistrationOutcome */
    private Closure $deregister;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizationId = Uuid::uuid7()->toString();
        $this->deregister     = static fn (): WebhookDeregistrationOutcome => WebhookDeregistrationOutcome::Removed;

        $registrar = $this->createStub(WebhookRegistrarInterface::class);
        $registrar->method('deregister')->willReturnCallback(fn (Source $source): WebhookDeregistrationOutcome => ($this->deregister)($source));
        $registry = $this->createStub(WebhookRegistrarRegistryInterface::class);
        $registry->method('hasProvider')->willReturn(true);
        $registry->method('forProvider')->willReturn($registrar);
        $this->serviceOverrides[WebhookRegistrarRegistryInterface::class] = $registry;

        $oauthProvider = $this->createStub(OAuthProviderPort::class);
        $oauthProvider->method('refreshAccessToken')->willReturn(new OAuthTokenData('new-access', 'new-refresh', 3600));
        $this->serviceOverrides[OAuthProviderPort::class] = $oauthProvider;
        $this->rebuildContainer();
    }

    #[Test]
    public function aTemporaryFailureKeepsPackagesAndTheNextSuccessfulAttemptDeletesThem(): void
    {
        $source           = $this->storeSource();
        $this->deregister = static fn (): WebhookDeregistrationOutcome => WebhookDeregistrationOutcome::Temporary;
        $runId            = $this->startDeletion($source);

        self::assertSame(5, $this->execute($source, $runId)->deferSeconds);
        self::assertSame(25, $this->execute($source, $runId)->deferSeconds);
        self::assertSame([1, 1], [$this->rowCount('sources'), $this->rowCount('packages')]);
        self::assertSame([
            'deletion_run_id' => $runId,
            'attempts'        => 2,
        ], $this->storedProviderConfig($source)['webhook_deregistration']);

        $this->deregister = static fn (): WebhookDeregistrationOutcome => WebhookDeregistrationOutcome::Removed;
        self::assertSame(SourceDeletionOutcome::Deleted, $this->execute($source, $runId)->outcome);
        self::assertSame([0, 0], [$this->rowCount('sources'), $this->rowCount('packages')]);
        self::assertSame([], $this->leftovers());
    }

    #[Test]
    #[DataProvider('firstStepExits')]
    public function theRefreshedOAuthTokenSurvivesEveryExitOfTheWebhookStep(
        ?WebhookDeregistrationOutcome $answer,
        bool $deletionFails,
        SourceDeletionOutcome $expected
    ): void {
        if ($deletionFails) {
            $artifacts = $this->createStub(SourceDeleteArtifactsPort::class);
            $artifacts->method('deleteRelatedArtifacts')->willThrowException(new RuntimeException('cleanup failed'));
            $this->serviceOverrides[SourceDeleteArtifactsPort::class] = $artifacts;
            $this->rebuildContainer();
        }
        $sourceOAuthAccount = $this->storeExpiredOAuthAccount();
        $source             = $this->storeSource($sourceOAuthAccount);
        $this->deregister   = function(Source $source) use ($answer): WebhookDeregistrationOutcome {
            self::assertSame('new-access', $this->get(SecretResolverInterface::class)->resolveSourceAuthorizationSecret($source->getIdentifier()->toString()));

            return $answer ?? throw new RuntimeException('unexpected');
        };

        self::assertSame($expected, $this->execute($source, $this->startDeletion($source))->outcome);

        $this->get(ORMInterface::class)->getHeap()->clean();
        $stored = $this->get(SourceOAuthAccountRepositoryInterface::class)->findById($sourceOAuthAccount->getIdentifier()->toString());
        self::assertInstanceOf(SourceOAuthAccount::class, $stored);
        self::assertSame('new-refresh', $this->get(SourceOAuthAccountSecrets::class)->decryptRefreshToken($stored));
    }

    /** @return iterable<string, array{?WebhookDeregistrationOutcome, bool, SourceDeletionOutcome}> */
    public static function firstStepExits(): iterable
    {
        yield 'temporary failure' => [WebhookDeregistrationOutcome::Temporary, false, SourceDeletionOutcome::Deferred];

        yield 'unexpected exception' => [null, false, SourceDeletionOutcome::Deferred];

        yield 'permanent failure' => [WebhookDeregistrationOutcome::Rejected, false, SourceDeletionOutcome::Deleted];

        yield 'removed, then the deletion fails' => [WebhookDeregistrationOutcome::Removed, true, SourceDeletionOutcome::RetryableFailure];

        yield 'permanent failure, then the deletion fails' => [WebhookDeregistrationOutcome::Rejected, true, SourceDeletionOutcome::RetryableFailure];
    }

    #[Test]
    public function aWebhookThatStaysIsRecordedOnce(): void
    {
        $source           = $this->storeSource();
        $this->deregister = static fn (): WebhookDeregistrationOutcome => WebhookDeregistrationOutcome::Rejected;
        $runId            = $this->startDeletion($source);

        self::assertSame(SourceDeletionOutcome::Deleted, $this->execute($source, $runId)->outcome);
        self::assertSame(SourceDeletionOutcome::AlreadyDeleted, $this->execute($source, $runId)->outcome);
        self::assertSame([[
            'provider'        => 'gitlab',
            'repository_url'  => $source->canonicalUrl(),
            'webhook_id'      => 'hook-1',
            'reason'          => 'rejected',
            'deletion_run_id' => $runId,
        ]], $this->leftovers());
    }

    #[Test]
    #[DataProvider('deletionPaths')]
    public function theSourceStaysWhenTheRecordCannotBeWritten(bool $force): void
    {
        $auditRecorder = $this->createStub(AuditRecorderPort::class);
        $auditRecorder->method('recordOnce')->willThrowException(new RuntimeException('audit failed'));
        $this->serviceOverrides[AuditRecorderPort::class] = $auditRecorder;
        $this->rebuildContainer();
        $source           = $this->storeSource();
        $this->deregister = static fn (): WebhookDeregistrationOutcome => WebhookDeregistrationOutcome::Rejected;
        $runId            = $this->startDeletion($source);

        if ($force) {
            try {
                $this->get(SourceCommandService::class)->deleteSource($source->getIdentifier()->toString());
                self::fail('The deletion was accepted.');
            } catch (RuntimeException $exception) {
                self::assertSame('audit failed', $exception->getMessage());
            }
        } else {
            self::assertSame(SourceDeletionOutcome::RetryableFailure, $this->execute($source, $runId)->outcome);
            self::assertSame(1, $this->rowCount('packages'));
        }

        self::assertSame(1, $this->rowCount('sources'));
    }

    /** @return iterable<string, array{bool}> */
    public static function deletionPaths(): iterable
    {
        yield 'job' => [false];

        yield 'forced' => [true];
    }

    #[Test]
    public function forcedDeletionTriesOnceAndRecordsTheWebhook(): void
    {
        $source           = $this->storeSource();
        $attempts         = 0;
        $this->deregister = static function() use (&$attempts): WebhookDeregistrationOutcome {
            ++$attempts;

            return WebhookDeregistrationOutcome::Temporary;
        };

        self::assertTrue($this->get(SourceCommandService::class)->deleteSource($source->getIdentifier()->toString()));
        self::assertSame(1, $attempts);
        self::assertSame(0, $this->rowCount('sources'));
        self::assertSame(['temporary'], array_map(static fn (array $context): mixed => $context['reason'], $this->leftovers()));
    }

    #[Test]
    #[DataProvider('writesWhileTheSourceRowIsLocked')]
    public function aConcurrentStatusSaveDoesNotDeadlockWithTheWebhookStep(
        WebhookDeregistrationOutcome $webhookDeregistrationOutcome,
        SourceDeletionOutcome $sourceDeletionOutcome
    ): void {
        if (! function_exists('pcntl_fork')) {
            self::markTestSkipped('This test requires the pcntl extension.');
        }

        $sourceProviderInstance = SourceProviderInstance::create(
            organizationId: $this->organizationId,
            providerType: SourceProviderInstance::PROVIDER_GITLAB_SELF_HOSTED,
            label: 'Company GitLab',
            baseUrl: 'https://gitlab.example.test',
            clientId: 'client-id',
            clientSecret: 'secret',
            authMode: SourceProviderInstance::AUTH_MODE_OAUTH2_AND_TOKEN,
        );
        $this->get(SourceProviderInstanceRepositoryInterface::class)->save($sourceProviderInstance);
        $source = $this->storeSource(sourceProviderInstance: $sourceProviderInstance);
        $runId  = $this->startDeletion($source);

        $errorPath = tempnam(sys_get_temp_dir(), 'packio-source-deletion-webhook-');
        self::assertIsString($errorPath);
        [$parentSocket, $childSocket] = $this->socketPair();
        $this->disconnectDatabaseBeforeFork();
        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid);

        if (0 === $pid) {
            try {
                fclose($parentSocket);
                fwrite($childSocket, $this->database()->getDriver(DatabaseInterface::WRITE)->query('SELECT pg_backend_pid()')->fetchColumn() . "\n");
                fgets($childSocket);
                // Takes the instance locks first and then waits for the source row.
                $this->get(SourceCommandService::class)->markSyncFailed($source->getIdentifier()->toString(), 'provider failed');

                exit(0);
            } catch (Throwable $throwable) {
                $this->recordChildError($errorPath, $throwable);

                exit(1);
            }
        }

        fclose($childSocket);
        stream_set_timeout($parentSocket, 10);
        $this->deregister = function() use ($parentSocket, $webhookDeregistrationOutcome): WebhookDeregistrationOutcome {
            $childBackendId = (int) fgets($parentSocket);
            fwrite($parentSocket, "\n");
            $this->waitUntilBlocked($childBackendId);

            return $webhookDeregistrationOutcome;
        };

        self::assertSame($sourceDeletionOutcome, $this->execute($source, $runId)->outcome);
        $this->assertChildExitedSuccessfully($pid, $errorPath);
        @unlink($errorPath);
    }

    /** @return iterable<string, array{WebhookDeregistrationOutcome, SourceDeletionOutcome}> */
    public static function writesWhileTheSourceRowIsLocked(): iterable
    {
        yield 'clearing the webhook id' => [WebhookDeregistrationOutcome::Removed, SourceDeletionOutcome::Deleted];

        yield 'counting the attempt' => [WebhookDeregistrationOutcome::Temporary, SourceDeletionOutcome::Deferred];
    }

    private function waitUntilBlocked(int $backendId): void
    {
        $deadline = hrtime(true) + 10_000_000_000;
        do {
            $blocked = $this->database()->getDriver(DatabaseInterface::WRITE)->query(
                'SELECT COUNT(*) FROM unnest(pg_blocking_pids(?)) AS blocker WHERE blocker = pg_backend_pid()',
                [$backendId],
            )->fetchColumn();
            if (0 < (int) $blocked) {
                return;
            }
            usleep(1_000);
        } while (hrtime(true) < $deadline);

        self::fail('The status save did not wait for the source row.');
    }

    private function execute(Source $source, string $deletionRunId): SourceDeletionExecutionResult
    {
        // The worker forgets loaded entities between jobs.
        $this->get(ORMInterface::class)->getHeap()->clean();

        return $this->get(SourceDeletionExecutionInterface::class)->execute(
            $source->getIdentifier()->toString(),
            $this->organizationId,
            $deletionRunId,
            '',
            new NullLogger(),
        );
    }

    private function startDeletion(Source $source): string
    {
        return (string) $this->get(SourceRepositoryInterface::class)
            ->initiateDeletion($source->getIdentifier()->toString(), $this->organizationId)->deletionRunId
        ;
    }

    private function storeSource(
        ?SourceOAuthAccount $sourceOAuthAccount = null,
        ?SourceProviderInstance $sourceProviderInstance = null
    ): Source {
        $provider = $sourceProviderInstance instanceof SourceProviderInstance ? $sourceProviderInstance->providerType() : 'gitlab';
        $source   = Source::register(
            organizationId: $this->organizationId,
            provider: $provider,
            canonicalUrl: 'https://gitlab.com/acme/webhook-retry',
            displayName: 'acme/webhook-retry',
            defaultRef: 'main',
            providerConfig: [
                'webhook_external_id' => 'hook-1',
            ],
        );
        $source->assignProviderInstance($sourceProviderInstance?->getIdentifier()->toString());
        if ($sourceOAuthAccount instanceof SourceOAuthAccount) {
            $providerAuthorization = ProviderAuthorization::authorizeFromOAuth(
                $this->organizationId,
                $provider,
                $sourceOAuthAccount->getIdentifier()->toString(),
                'oauth2',
                [],
            );
            $this->get(ProviderAuthorizationRepositoryInterface::class)->save($providerAuthorization);
            $source->assignProviderAuthorization($providerAuthorization->getIdentifier()->toString());
        }
        $this->get(SourceRepositoryInterface::class)->save($source);
        $this->get(PackageRepositoryInterface::class)->save(new Package(
            organizationId: $this->organizationId,
            name: self::PACKAGE,
            sourceId: $source->getIdentifier()->toString(),
            sourceType: $provider,
            sourceUrl: $source->canonicalUrl(),
        ));

        return $source;
    }

    private function storeExpiredOAuthAccount(): SourceOAuthAccount
    {
        $tokens             = $this->get(SourceOAuthAccountSecrets::class)->encryptForStorage('old-access', 'old-refresh');
        $sourceOAuthAccount = new SourceOAuthAccount(
            userId: Uuid::uuid7()->toString(),
            provider: 'gitlab',
            providerUserId: Uuid::uuid7()->toString(),
            accessToken: $tokens['access_token'],
            refreshToken: $tokens['refresh_token'],
            tokenExpiresAt: new Chronos('-1 hour'),
        );
        $this->get(SourceOAuthAccountRepositoryInterface::class)->save($sourceOAuthAccount);

        return $sourceOAuthAccount;
    }

    /** @return list<array<string, mixed>> */
    private function leftovers(): array
    {
        return array_map(
            static fn (AuditEntryDto $auditEntryDto): array => $auditEntryDto->context,
            $this->get(AuditApiFacadeInterface::class)->recentByOrganizationAndEvent($this->organizationId, self::EVENT, new Chronos('-1 hour'), 20),
        );
    }

    /** @return array<string, mixed> */
    private function storedProviderConfig(Source $source): array
    {
        $rows = $this->database()->select('provider_config')->from('sources')->where('uuid', $source->getIdentifier()->toString())->fetchAll();

        return json_decode((string) $rows[0]['provider_config'], true, flags: JSON_THROW_ON_ERROR);
    }

    private function rowCount(string $table): int
    {
        return $this->database()->select()->from($table)->where('organization_id', $this->organizationId)->count();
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
     * @param class-string<T> $class
     *
     * @return T
     */
    private function get(string $class): object
    {
        $service = $this->getService($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
