<?php

declare(strict_types=1);

namespace PackioTest\Unit\Registry\Infrastructure\Adapter;

use Packio\Registry\Infrastructure\Adapter\ReleaseApiFacadeAdapter;
use Packio\Release\Api\ReleaseApiFacadeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReleaseApiFacadeAdapter::class)]
final class ReleaseApiFacadeAdapterTest extends TestCase
{
    #[Test]
    public function returnsArchiveReferencesOfThePackage(): void
    {
        $references = [[
            'version'     => '1.0.0',
            'reference'   => 'ref',
            'storage_key' => null,
        ]];
        $facade     = $this->createMock(ReleaseApiFacadeInterface::class);
        $facade->expects(self::once())->method('archiveReferencesForPackage')
            ->with('vendor/package', 'org-1')
            ->willReturn($references)
        ;

        self::assertSame(
            $references,
            new ReleaseApiFacadeAdapter($facade)->archiveReferencesForPackage('org-1', 'vendor/package'),
        );
    }
}
