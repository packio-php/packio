<?php

declare(strict_types=1);

namespace PackioTest\Unit\Registry\Infrastructure\Adapter;

use Packio\Organization\Api\OrganizationApiFacadeInterface;
use Packio\Registry\Infrastructure\Adapter\OrganizationApiFacadeAdapter;
use Packio\Shared\Api\Dto\OrganizationDto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(OrganizationApiFacadeAdapter::class)]
final class OrganizationApiFacadeAdapterTest extends TestCase
{
    #[Test]
    #[DataProvider('organizations')]
    public function reportsOnlyAnOrganizationUnderDeletionAsDeleting(?string $status, bool $expected): void
    {
        $facade = $this->createStub(OrganizationApiFacadeInterface::class);
        $facade->method('findOrganization')->willReturn(
            null === $status ? null : new OrganizationDto(id: 'org-1', slug: 'acme', name: 'Acme', status: $status),
        );

        self::assertSame($expected, new OrganizationApiFacadeAdapter($facade)->isDeleting('org-1'));
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function organizations(): iterable
    {
        yield 'deleting' => ['deleting', true];

        yield 'active' => ['active', false];

        yield 'missing' => [null, false];
    }
}
