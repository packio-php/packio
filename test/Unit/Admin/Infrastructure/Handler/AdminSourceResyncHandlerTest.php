<?php

declare(strict_types=1);

namespace PackioTest\Unit\Admin\Infrastructure\Handler;

use Laminas\Diactoros\ServerRequest;
use Packio\Admin\Infrastructure\Handler\AdminSourceResyncHandler;
use Packio\Application\Inertia\InertiaNotificationMessenger;
use Packio\Application\Infrastructure\Http\RequestContextAttributes;
use Packio\Audit\Api\AuditApiFacadeInterface;
use Packio\Organization\Api\OrganizationApiFacadeInterface;
use Packio\Shared\Api\Dto\OrganizationDto;
use Packio\Source\Api\Dto\SourceDto;
use Packio\Source\Api\SourceApiFacadeInterface;
use PackioTest\Unit\Application\Middleware\TestInertia;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Sirix\InertiaPsr15\Middleware\InertiaMiddleware;

final class AdminSourceResyncHandlerTest extends TestCase
{
    private const string SOURCE_ID = '0b9a4c3e-1d2f-4a5b-8c6d-7e8f9a0b1c2d';

    public function testLogsSchedulingFailureWithoutAuditEvent(): void
    {
        $sources = $this->createStub(SourceApiFacadeInterface::class);
        $sources->method('findSource')->willReturn(
            new SourceDto(self::SOURCE_ID, 'github', 'github', 'name', '', '', 'owner', 'repo', 'main', 'organization'),
        );
        $sources->method('scheduleSourceSync')->willThrowException(new RuntimeException('queue down'));
        $organizations = $this->createStub(OrganizationApiFacadeInterface::class);
        $organizations->method('findOrganization')->willReturn(new OrganizationDto('organization', 'org', 'Org'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with(self::anything(), self::callback(static fn (array $context): bool => self::SOURCE_ID === $context['source_id']))
        ;
        $audit = $this->createMock(AuditApiFacadeInterface::class);
        $audit->expects(self::never())->method('record');
        $testInertia = new TestInertia();

        $response = new AdminSourceResyncHandler($organizations, $sources, $audit, $logger, new InertiaNotificationMessenger())->handle(
            new ServerRequest()->withAttribute('sourceId', self::SOURCE_ID)
                ->withAttribute(RequestContextAttributes::CURRENT_USER_ID, 'actor')
                ->withAttribute(InertiaMiddleware::INERTIA_ATTRIBUTE, $testInertia),
        );

        self::assertSame('/admin/sources', $response->getHeaderLine('Location'));
        self::assertSame([
            'error' => 'Unable to schedule re-sync.',
        ], $testInertia->flash);
    }
}
