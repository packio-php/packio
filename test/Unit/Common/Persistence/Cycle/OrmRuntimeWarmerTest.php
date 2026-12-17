<?php

declare(strict_types=1);

namespace PackioTest\Unit\Common\Persistence\Cycle;

use Common\Persistence\Cycle\OrmRuntimeWarmer;
use Cycle\ORM\Heap\HeapInterface;
use Cycle\ORM\ORMInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(OrmRuntimeWarmer::class)]
final class OrmRuntimeWarmerTest extends TestCase
{
    #[Test]
    public function itTouchesTheOrmSoItIsBuiltBeforeTheFirstRequest(): void
    {
        $orm = $this->createMock(ORMInterface::class);
        $orm->expects(self::once())->method('getHeap')->willReturn($this->createStub(HeapInterface::class));

        new OrmRuntimeWarmer($orm)->warmup();
    }
}
