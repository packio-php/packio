<?php

declare(strict_types=1);

namespace Packio\Admin\Infrastructure\Request;

use Yiisoft\Validator\Rule\Required;
use Yiisoft\Validator\Rule\Uuid;

final readonly class AdminStorageCleanupRequest
{
    public function __construct(#[Required] #[Uuid] public string $runId = '') {}
}
