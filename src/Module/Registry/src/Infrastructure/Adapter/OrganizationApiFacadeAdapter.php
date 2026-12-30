<?php

declare(strict_types=1);

namespace Packio\Registry\Infrastructure\Adapter;

use Packio\Organization\Api\OrganizationApiFacadeInterface;
use Packio\Registry\Application\Port\OrganizationStatusPort;

final readonly class OrganizationApiFacadeAdapter implements OrganizationStatusPort
{
    public function __construct(private OrganizationApiFacadeInterface $organizationApiFacade) {}

    public function isDeleting(string $organizationId): bool
    {
        return 'deleting' === $this->organizationApiFacade->findOrganization($organizationId)?->status;
    }
}
