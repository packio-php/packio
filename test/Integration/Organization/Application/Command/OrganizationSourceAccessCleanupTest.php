<?php

declare(strict_types=1);

namespace PackioTest\Integration\Organization\Application\Command;

use Cycle\Database\DatabaseInterface;
use Cycle\Database\DatabaseProviderInterface;
use Cycle\Migrations\Capsule;
use Migration\DeleteSourceAccessOfDeletedOrganizations;
use Packio\Organization\Api\OrganizationApiFacadeInterface;
use Packio\Organization\Application\Command\OrganizationDeletionService;
use Packio\Source\Domain\Entity\ProviderAuthorization;
use Packio\Source\Domain\Entity\SourceOAuthAccount;
use Packio\Source\Domain\Entity\SourceProviderInstance;
use Packio\Source\Infrastructure\Persistence\Cycle\ProviderAuthorizationRepository;
use Packio\Source\Infrastructure\Persistence\Cycle\SourceOAuthAccountRepository;
use Packio\Source\Infrastructure\Persistence\Cycle\SourceProviderInstanceRepository;
use PackioTest\Support\Base\IntegrationTestCase;
use PHPUnit\Framework\Attributes\Test;
use Ramsey\Uuid\Uuid;

use function array_column;
use function bin2hex;
use function random_bytes;
use function sort;

require_once __DIR__ . '/../../../../../data/db/cycle/migrations/20261225.120000_0_0_default_delete_source_access_of_deleted_organizations.php';

final class OrganizationSourceAccessCleanupTest extends IntegrationTestCase
{
    private string $deletedOrganizationId;

    /** @var array<string, list<string>> */
    private array $expectedRemaining;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deletedOrganizationId = $this->organization();
        $keptOrganizationId          = $this->organization();

        $deletedInstance = $this->instance($this->deletedOrganizationId);
        $keptInstance    = $this->instance($keptOrganizationId);

        $ownAccount    = $this->account();
        $sharedAccount = $this->account();
        $this->account($deletedInstance);
        $keptInstanceAccount = $this->account($keptInstance);
        $unlinkedAccount     = $this->account();

        $this->authorization($this->deletedOrganizationId, $ownAccount);
        $this->authorization($this->deletedOrganizationId, $sharedAccount);
        $keptAuthorization = $this->authorization($keptOrganizationId, $sharedAccount);

        $this->expectedRemaining = [
            'provider_authorizations'   => [$keptAuthorization],
            'source_oauth_accounts'     => [$sharedAccount, $keptInstanceAccount, $unlinkedAccount],
            'source_provider_instances' => [$keptInstance],
        ];
    }

    #[Test]
    public function finalizeDeletesSourceAccessAndKeepsAccountsOfOtherOrganizations(): void
    {
        $deletionRunId = Uuid::uuid7()->toString();
        $this->database()->update('organizations')->values([
            'active'          => false,
            'status'          => 'deleting',
            'deletion_run_id' => $deletionRunId,
        ])->where('uuid', $this->deletedOrganizationId)->run();

        /** @var OrganizationDeletionService $organizationDeletionService */
        $organizationDeletionService = $this->getService(OrganizationDeletionService::class);
        $result                      = $organizationDeletionService->finalize($this->deletedOrganizationId, $deletionRunId);

        self::assertTrue($result['deleted'] ?? false);
        $this->assertRemaining();
    }

    #[Test]
    public function migrationDeletesSourceAccessOfAlreadyDeletedOrganizations(): void
    {
        $this->database()->delete('organizations')->where('uuid', $this->deletedOrganizationId)->run();

        new DeleteSourceAccessOfDeletedOrganizations()
            ->withCapsule(new Capsule($this->database()))
            ->up()
        ;

        $this->assertRemaining();
    }

    private function assertRemaining(): void
    {
        foreach ($this->expectedRemaining as $table => $expected) {
            $actual = array_column($this->database()->select('uuid')->from($table)->fetchAll(), 'uuid');
            sort($actual);
            sort($expected);
            self::assertSame($expected, $actual, $table);
        }
    }

    private function database(): DatabaseInterface
    {
        $databaseProvider = $this->getService('dbal');
        self::assertInstanceOf(DatabaseProviderInterface::class, $databaseProvider);

        return $databaseProvider->database();
    }

    private function organization(): string
    {
        /** @var OrganizationApiFacadeInterface $organizations */
        $organizations = $this->getService(OrganizationApiFacadeInterface::class);

        return $organizations->registerOrganization('source-access-' . bin2hex(random_bytes(6)))->id;
    }

    private function instance(string $organizationId): string
    {
        $sourceProviderInstance = new SourceProviderInstance(
            organizationId: $organizationId,
            providerType: SourceProviderInstance::PROVIDER_FORGEJO,
            label: 'Forgejo',
            baseUrl: 'https://git.example.com',
            clientId: 'client',
            clientSecret: 'enc-secret',
        );
        $sourceProviderInstance->setIdentifier(Uuid::uuid7());

        /** @var SourceProviderInstanceRepository $repository */
        $repository = $this->getService(SourceProviderInstanceRepository::class);
        $repository->save($sourceProviderInstance);

        return $sourceProviderInstance->getIdentifier()->toString();
    }

    private function account(?string $providerInstanceId = null): string
    {
        $sourceOAuthAccount = new SourceOAuthAccount(
            userId: 'user-1',
            provider: 'github',
            providerUserId: Uuid::uuid7()->toString(),
            accessToken: 'enc-access',
            refreshToken: 'enc-refresh',
        );
        $sourceOAuthAccount->setIdentifier(Uuid::uuid7());
        if (null !== $providerInstanceId) {
            $sourceOAuthAccount->assignProviderInstance($providerInstanceId, 'https://git.example.com');
        }

        /** @var SourceOAuthAccountRepository $repository */
        $repository = $this->getService(SourceOAuthAccountRepository::class);
        $repository->save($sourceOAuthAccount);

        return $sourceOAuthAccount->getIdentifier()->toString();
    }

    private function authorization(string $organizationId, string $sourceOAuthAccountId): string
    {
        $providerAuthorization = ProviderAuthorization::authorizeFromOAuth(
            organizationId: $organizationId,
            provider: 'github',
            sourceOAuthAccountId: $sourceOAuthAccountId,
            authStrategy: 'oauth2',
            configuration: [],
        );
        $providerAuthorization->setIdentifier(Uuid::uuid7());

        /** @var ProviderAuthorizationRepository $repository */
        $repository = $this->getService(ProviderAuthorizationRepository::class);
        $repository->save($providerAuthorization);

        return $providerAuthorization->getIdentifier()->toString();
    }
}
