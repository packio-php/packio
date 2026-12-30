<?php

declare(strict_types=1);

namespace PackioTest\Unit\Admin\Infrastructure\Handler;

use Laminas\Diactoros\ServerRequest;
use Packio\Admin\Infrastructure\Handler\AdminOrganizationResyncSourcesHandler;
use Packio\Application\Inertia\InertiaNotificationMessenger;
use Packio\Application\Infrastructure\Http\RequestContextAttributes;
use Packio\Audit\Api\AuditApiFacadeInterface;
use Packio\Organization\Api\OrganizationApiFacadeInterface;
use Packio\Shared\Api\Dto\OrganizationDto;
use Packio\Source\Api\Dto\SourceDto;
use Packio\Source\Api\SourceApiFacadeInterface;
use PackioTest\Unit\Application\Middleware\TestInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Sirix\InertiaPsr15\Middleware\InertiaMiddleware;

final class AdminOrganizationResyncSourcesHandlerTest extends TestCase
{
    private const string ORGANIZATION_ID = '0b9a4c3e-1d2f-4a5b-8c6d-7e8f9a0b1c2d';

    /**
     * @param list<string>         $sourceIds source ids; "inactive" is skipped, "broken" fails to enqueue
     * @param array<string, mixed> $flash
     * @param array{int, int, int} $counts    queued, skipped, failed
     */
    #[DataProvider('results')]
    public function testReportsResult(array $sourceIds, array $flash, int $errors, array $counts): void
    {
        $organizations = $this->createStub(OrganizationApiFacadeInterface::class);
        $organizations->method('findOrganization')->willReturn(new OrganizationDto(self::ORGANIZATION_ID, 'org', 'Org'));
        $sources = $this->createStub(SourceApiFacadeInterface::class);
        $list    = [];
        foreach ($sourceIds as $sourceId) {
            $list[] = new SourceDto($sourceId, 'github', 'github', 'name', '', '', 'owner', 'repo', 'main', self::ORGANIZATION_ID, active: 'inactive' !== $sourceId);
        }
        $sources->method('sourcesForOrganization')->willReturn($list);
        $sources->method('scheduleSourceSync')->willReturnCallback(static function(string $sourceId): void {
            if ('broken' === $sourceId) {
                throw new RuntimeException('queue down');
            }
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly($errors))->method('error')
            ->with(self::anything(), self::callback(static fn (array $context): bool => 'broken' === $context['source_id']))
        ;
        $audit = $this->createMock(AuditApiFacadeInterface::class);
        $audit->expects(self::once())->method('record')
            ->with(self::anything(), self::callback(static fn (array $context): bool => $counts === [$context['queued'], $context['skipped'], $context['failed']]))
        ;
        $testInertia = new TestInertia();

        $response = new AdminOrganizationResyncSourcesHandler($organizations, $sources, $audit, $logger, new InertiaNotificationMessenger())->handle(
            new ServerRequest()->withAttribute('organizationId', self::ORGANIZATION_ID)
                ->withAttribute(RequestContextAttributes::CURRENT_USER_ID, 'actor')
                ->withAttribute(InertiaMiddleware::INERTIA_ATTRIBUTE, $testInertia),
        );

        self::assertSame('/admin/organizations/' . self::ORGANIZATION_ID, $response->getHeaderLine('Location'));
        if (isset($testInertia->flash['toasts'])) {
            self::assertCount(1, $testInertia->flash['toasts']);
            $toast              = $testInertia->flash['toasts'][0];
            $testInertia->flash = [
                $toast['type'] => $toast['message'],
            ];
        }
        self::assertSame($flash, $testInertia->flash);
    }

    /** @return iterable<string, array{list<string>, array<string, string>, int, array{int, int, int}}> */
    public static function results(): iterable
    {
        yield 'success' => [['one', 'inactive'], [
            'success' => 'Re-sync: 1 queued, 1 skipped.',
        ], 0, [1, 1, 0]];

        yield 'one failure does not stop the rest' => [['one', 'broken', 'two', 'three', 'inactive'], [
            'error' => 'Re-sync: 3 queued, 1 skipped, 1 failed.',
        ], 1, [3, 1, 1]];

        yield 'only failures' => [['broken'], [
            'error' => 'Re-sync: 0 queued, 0 skipped, 1 failed.',
        ], 1, [0, 0, 1]];

        yield 'nothing queued' => [['inactive'], [
            'info' => 'No sources to re-sync: 1 skipped.',
        ], 0, [0, 1, 0]];

        yield 'no sources' => [[], [
            'info' => 'No sources to re-sync: 0 skipped.',
        ], 0, [0, 0, 0]];
    }
}
