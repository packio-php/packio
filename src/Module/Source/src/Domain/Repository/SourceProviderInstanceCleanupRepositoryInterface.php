<?php

declare(strict_types=1);

namespace Packio\Source\Domain\Repository;

use Packio\Source\Domain\Dto\SourceProviderInstanceCleanupResult;
use Packio\Source\Domain\Entity\ProviderAuthorization;

interface SourceProviderInstanceCleanupRepositoryInterface
{
    public function deleteStrict(string $organizationId, string $providerInstanceId): void;

    public function deleteWithInactiveAuthorizations(
        string $organizationId,
        string $providerInstanceId
    ): SourceProviderInstanceCleanupResult;

    /**
     * Deletes the authorization and, when no other one uses it, its OAuth account.
     *
     * @param null|callable(): void $beforeDelete runs first in the same transaction
     */
    public function deleteAuthorization(ProviderAuthorization $providerAuthorization, ?callable $beforeDelete = null): void;

    /**
     * Deletes every provider authorization and provider instance of the organization,
     * and the OAuth accounts that no other organization uses.
     */
    public function deleteForOrganization(string $organizationId): void;
}
