<?php

declare(strict_types=1);

namespace Common\Infrastructure\ObjectMapper;

use Sirix\Mezzio\RoadRunner\Runtime\RuntimeWarmerInterface;
use Sirix\ObjectMapper\Contract\WarmableObjectMapperInterface;

final readonly class ObjectMapperRuntimeWarmer implements RuntimeWarmerInterface
{
    public function __construct(private WarmableObjectMapperInterface $objectMapper) {}

    public function warmup(): void
    {
        $this->objectMapper->warmup();
    }
}
