<?php

declare(strict_types=1);

namespace Common\Persistence\Cycle;

use Cycle\ORM\ORMInterface;
use Sirix\Mezzio\RoadRunner\Runtime\RuntimeWarmerInterface;

/**
 * Builds the ORM before the first request so the compiled schema file exists when /ready is probed.
 */
final readonly class OrmRuntimeWarmer implements RuntimeWarmerInterface
{
    public function __construct(private ORMInterface $orm) {}

    public function warmup(): void
    {
        // Resolving the constructor argument is the warmup; the heap resetter is attached by the orm delegator.
        $this->orm->getHeap();
    }
}
