<?php

declare(strict_types=1);

namespace Packio\Registry\Application\Port;

interface OrganizationStatusPort
{
    /** False for an organization that does not exist. */
    public function isDeleting(string $organizationId): bool;
}
