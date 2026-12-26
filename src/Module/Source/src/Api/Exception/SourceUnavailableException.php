<?php

declare(strict_types=1);

namespace Packio\Source\Api\Exception;

use RuntimeException;

/** The source is being deleted or no longer exists, so nothing may be published for it. */
final class SourceUnavailableException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Source is being deleted or no longer exists.');
    }
}
