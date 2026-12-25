<?php

declare(strict_types=1);

namespace Packio\Source\Infrastructure\Persistence\Cycle;

use Cycle\Database\DatabaseInterface;
use Packio\Source\Api\Exception\SourceProviderInstanceException;
use Packio\Source\Domain\Dto\SourceProviderInstanceCleanupResult;
use Packio\Source\Domain\Entity\ProviderAuthorization;
use Packio\Source\Domain\Entity\Source;
use Packio\Source\Domain\Entity\SourceOAuthAccount;
use Packio\Source\Domain\Entity\SourceProviderInstance;
use Packio\Source\Domain\Repository\SourceProviderInstanceCleanupRepositoryInterface;
use Packio\Source\Domain\Repository\SourceRepositoryInterface;
use RuntimeException;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function sort;

final readonly class SourceProviderInstanceCleanupRepository implements SourceProviderInstanceCleanupRepositoryInterface
{
    public function __construct(
        private SourceProviderInstanceRepository $sourceProviderInstanceRepository,
        private SourceRepositoryInterface $sourceRepository,
        private ProviderAuthorizationRepository $providerAuthorizationRepository,
        private SourceOAuthAccountRepository $sourceOAuthAccountRepository,
    ) {}

    public function deleteStrict(string $organizationId, string $providerInstanceId): void
    {
        $this->sourceProviderInstanceRepository->transactionally(function(DatabaseInterface $database) use ($organizationId, $providerInstanceId): void {
            $this->lockProviderInstanceDependencies($database, $organizationId, $providerInstanceId);
            $sourceProviderInstance       = $this->requireLockedInstance($organizationId, $providerInstanceId);
            $authorizations               = $this->providerAuthorizationRepository->findLockedByProviderInstance($providerInstanceId, $organizationId);
            $sources                      = $this->lockedSourcesForInstanceAndAuthorizations(
                $organizationId,
                $providerInstanceId,
                $authorizations,
            );
            if ([] !== $sources || [] !== $authorizations) {
                throw SourceProviderInstanceException::inUse();
            }

            foreach ($this->sourceOAuthAccountRepository->findLockedByProviderInstance($providerInstanceId) as $sourceOAuthAccount) {
                $this->sourceOAuthAccountRepository->deleteAndFlush($sourceOAuthAccount);
            }

            $this->sourceProviderInstanceRepository->deleteAndFlush($sourceProviderInstance);
        });
    }

    public function deleteWithInactiveAuthorizations(
        string $organizationId,
        string $providerInstanceId
    ): SourceProviderInstanceCleanupResult {
        $result = $this->sourceProviderInstanceRepository->transactionally(function(DatabaseInterface $database) use ($organizationId, $providerInstanceId): SourceProviderInstanceCleanupResult {
            $this->lockProviderInstanceDependencies($database, $organizationId, $providerInstanceId);
            $sourceProviderInstance       = $this->requireLockedInstance($organizationId, $providerInstanceId);
            $authorizations               = $this->providerAuthorizationRepository->findLockedByProviderInstance($providerInstanceId, $organizationId);
            $sources                      = $this->lockedSourcesForInstanceAndAuthorizations(
                $organizationId,
                $providerInstanceId,
                $authorizations,
            );
            foreach ($authorizations as $authorization) {
                if ('inactive' !== $authorization->status()) {
                    throw SourceProviderInstanceException::inUse();
                }
            }

            if ([] !== $sources) {
                throw SourceProviderInstanceException::inUse();
            }

            foreach ($authorizations as $authorization) {
                $this->providerAuthorizationRepository->deleteAndFlush($authorization);
            }

            $sourceOAuthAccounts = $this->sourceOAuthAccountRepository->findLockedByProviderInstance($providerInstanceId);
            foreach ($sourceOAuthAccounts as $sourceOAuthAccount) {
                $this->sourceOAuthAccountRepository->deleteAndFlush($sourceOAuthAccount);
            }

            $this->sourceProviderInstanceRepository->deleteAndFlush($sourceProviderInstance);

            return new SourceProviderInstanceCleanupResult(count($authorizations), count($sourceOAuthAccounts));
        });

        if (! $result instanceof SourceProviderInstanceCleanupResult) {
            throw new RuntimeException('Source provider instance cleanup transaction did not return a result.');
        }

        return $result;
    }

    public function deleteAuthorization(ProviderAuthorization $providerAuthorization, ?callable $beforeDelete = null): void
    {
        $this->sourceProviderInstanceRepository->transactionally(function() use ($providerAuthorization, $beforeDelete): void {
            if (null !== $beforeDelete) {
                $beforeDelete();
            }

            $this->providerAuthorizationRepository->deleteAndFlush($providerAuthorization);
            $this->deleteAccountIfUnused((string) $providerAuthorization->sourceOAuthAccountId());
        });
    }

    public function deleteForOrganization(string $organizationId): void
    {
        $this->sourceProviderInstanceRepository->transactionally(function(DatabaseInterface $database) use ($organizationId): void {
            $instances  = $this->sourceProviderInstanceRepository->findByOrganization($organizationId);
            $accountIds = [];
            foreach ($instances as $instance) {
                $instanceId = $instance->getIdentifier()->toString();
                $this->lockProviderInstanceDependencies($database, $organizationId, $instanceId);
                foreach ($this->sourceOAuthAccountRepository->findByProviderInstance($instanceId) as $sourceOAuthAccount) {
                    $accountIds[] = $sourceOAuthAccount->getIdentifier()->toString();
                }
            }

            foreach ($this->providerAuthorizationRepository->findByOrganization($organizationId) as $authorization) {
                $accountIds[] = (string) $authorization->sourceOAuthAccountId();
                $this->providerAuthorizationRepository->deleteAndFlush($authorization);
            }

            // Fixed lock order: another organization sharing these accounts may be deleted at the same time.
            $accountIds = array_unique(array_filter($accountIds));
            sort($accountIds);
            foreach ($accountIds as $accountId) {
                $this->deleteAccountIfUnused($accountId);
            }

            foreach ($instances as $instance) {
                $this->sourceProviderInstanceRepository->deleteAndFlush($instance);
            }
        });
    }

    private function deleteAccountIfUnused(string $accountId): void
    {
        if ('' === $accountId) {
            return;
        }

        // Counted only after the lock: a concurrent deletion of the last other authorization has committed by then.
        $this->sourceOAuthAccountRepository->withLockedById($accountId, function(SourceOAuthAccount $sourceOAuthAccount) use ($accountId): void {
            if (0 === $this->providerAuthorizationRepository->countBySourceOAuthAccountId($accountId)) {
                $this->sourceOAuthAccountRepository->deleteAndFlush($sourceOAuthAccount);
            }
        });
    }

    private function requireLockedInstance(string $organizationId, string $providerInstanceId): SourceProviderInstance
    {
        $instance = $this->sourceProviderInstanceRepository->findLockedByIdInOrganization($providerInstanceId, $organizationId);
        if (! $instance instanceof SourceProviderInstance) {
            throw SourceProviderInstanceException::notFound();
        }

        return $instance;
    }

    /**
     * @param list<ProviderAuthorization> $authorizations
     *
     * @return list<Source>
     */
    private function lockedSourcesForInstanceAndAuthorizations(
        string $organizationId,
        string $providerInstanceId,
        array $authorizations,
    ): array {
        $sources          = [];
        foreach ($this->sourceRepository->findLockedByProviderInstance($providerInstanceId, $organizationId) as $source) {
            $sources[$source->getIdentifier()->toString()] = $source;
        }
        $authorizationIds = array_map(
            static fn (ProviderAuthorization $providerAuthorization): string => $providerAuthorization->getIdentifier()->toString(),
            $authorizations,
        );
        foreach ($this->sourceRepository->findLockedByProviderAuthorizationIds($authorizationIds, $organizationId) as $source) {
            $sources[$source->getIdentifier()->toString()] = $source;
        }

        return array_values($sources);
    }

    private function lockProviderInstanceDependencies(
        DatabaseInterface $database,
        string $organizationId,
        string $providerInstanceId,
    ): void {
        $database->query(
            'SELECT pg_advisory_xact_lock(hashtext(?))',
            ['source-provider-instance-dependencies:' . $organizationId . ':' . $providerInstanceId],
        );
    }
}
