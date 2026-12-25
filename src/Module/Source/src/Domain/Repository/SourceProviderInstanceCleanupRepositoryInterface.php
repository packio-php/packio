<?php

declare(strict_types=1);

namespace Packio\Source\Domain\Repository;

use Packio\Source\Domain\Dto\SourceProviderInstanceCleanupResult;

interface SourceProviderInstanceCleanupRepositoryInterface
{
    public function deleteStrict(string $organizationId, string $providerInstanceId): void;

    public function deleteWithInactiveAuthorizations(
        string $organizationId,
        string $providerInstanceId
    ): SourceProviderInstanceCleanupResult;

    /**
     * Deletes every provider authorization and provider instance of the organization,
     * and the OAuth accounts that no other organization uses.
     */
    public function deleteForOrganization(string $organizationId): void;
}
