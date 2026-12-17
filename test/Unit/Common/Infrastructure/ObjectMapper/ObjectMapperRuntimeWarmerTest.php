<?php

declare(strict_types=1);

namespace PackioTest\Unit\Common\Infrastructure\ObjectMapper;

use Common\Infrastructure\ObjectMapper\ObjectMapperRuntimeWarmer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sirix\ObjectMapper\Contract\WarmableObjectMapperInterface;

#[CoversClass(ObjectMapperRuntimeWarmer::class)]
final class ObjectMapperRuntimeWarmerTest extends TestCase
{
    #[Test]
    public function itWarmsTheObjectMapper(): void
    {
        $objectMapper = $this->createMock(WarmableObjectMapperInterface::class);
        $objectMapper->expects(self::once())->method('warmup')->willReturn([]);

        new ObjectMapperRuntimeWarmer($objectMapper)->warmup();
    }
}
