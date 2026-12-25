<?php

declare(strict_types=1);

namespace Packio\Organization\Infrastructure\Request;

final readonly class OrganizationMemberRemoveRequest
{
    public function __construct(public bool $revokeTokens = false) {}
}
