<?php

declare(strict_types=1);

namespace Packio\Source\Application\Service;

enum WebhookDeregistrationOutcome: string
{
    /** The webhook is gone, whether deleted now or earlier. */
    case Removed   = 'removed';

    /** The provider did not answer or failed; another attempt may succeed. */
    case Temporary = 'temporary';

    /** The provider refused or no usable token exists; repeating does not help. */
    case Rejected  = 'rejected';
}
