<?php

declare(strict_types=1);

namespace Packio\Registry\Application\Port;

interface OrganizationStatusPort
{
    /**
     * False for an organization that does not exist. The answer describes the moment of the call:
     * a deletion may start right after it, so ask again before every use.
     */
    public function isDeleting(string $organizationId): bool;
}
