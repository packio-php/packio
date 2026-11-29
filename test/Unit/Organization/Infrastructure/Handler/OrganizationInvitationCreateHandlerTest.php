<?php

declare(strict_types=1);

namespace PackioTest\Unit\Organization\Infrastructure\Handler;

use Laminas\Diactoros\ServerRequest;
use Packio\Application\Inertia\InertiaNotificationMessenger;
use Packio\Application\Infrastructure\Http\RequestContextAttributes;
use Packio\Organization\Api\Dto\OrganizationInvitationDto;
use Packio\Organization\Api\OrganizationApiFacadeInterface;
use Packio\Organization\Infrastructure\Handler\OrganizationInvitationCreateHandler;
use Packio\Organization\Infrastructure\Request\InvitationCreateRequest;
use Packio\Shared\Api\Dto\OrganizationDto;
use Packio\Shared\Domain\Organization\ActorContext;
use PackioTest\Unit\Application\Middleware\TestInertia;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sirix\InertiaPsr15\Middleware\InertiaMiddleware;

use function json_encode;

#[CoversClass(OrganizationInvitationCreateHandler::class)]
final class OrganizationInvitationCreateHandlerTest extends TestCase
{
    #[Test]
    public function itFlashesTheCreatedInvitationIdWithoutTokenOrLink(): void
    {
        $facade = $this->createMock(OrganizationApiFacadeInterface::class);
        $facade->expects(self::once())->method('createInvitationInContext')->willReturn(
            new OrganizationInvitationDto('inv-1', 'org', 'actor', 'secret-token', 'member', 'pending'),
        );
        $testInertia = new TestInertia();

        $response = new OrganizationInvitationCreateHandler($facade, new InertiaNotificationMessenger())->handle(
            new ServerRequest()
                ->withAttribute(RequestContextAttributes::CURRENT_ORGANIZATION, new OrganizationDto('org', 'org', 'Org'))
                ->withAttribute(RequestContextAttributes::ORGANIZATION_ACTOR_CONTEXT, new ActorContext('org', 'actor', 'owner'))
                ->withAttribute(InvitationCreateRequest::class, new InvitationCreateRequest('member'))
                ->withAttribute(InertiaMiddleware::INERTIA_ATTRIBUTE, $testInertia),
        );

        self::assertSame('/organization/org/members', $response->getHeaderLine('Location'));
        self::assertSame([
            'id' => 'inv-1',
        ], $testInertia->flash['created_invitation']);
        self::assertSame('Invitation created.', $testInertia->flash['success']);
        self::assertStringNotContainsString('secret-token', json_encode($testInertia->flash, JSON_THROW_ON_ERROR));
    }
}
