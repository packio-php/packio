<?php

declare(strict_types=1);

namespace PackioTest\Unit\Source\Infrastructure\Handler;

use Common\Exception\PublicValidationException;
use Common\Provider\SourceProviderMetadataCatalog;
use Laminas\Diactoros\ServerRequest;
use Mezzio\Session\Session;
use Mezzio\Session\SessionMiddleware;
use Packio\Application\Inertia\InertiaNotificationMessenger;
use Packio\Application\Inertia\ValidationRedirectState;
use Packio\Application\Infrastructure\Http\RequestContextAttributes;
use Packio\Shared\Api\Dto\OrganizationDto;
use Packio\Shared\Domain\Organization\ActorContext;
use Packio\Source\Api\Dto\ProviderAuthorizationDto;
use Packio\Source\Api\SourceApiFacadeInterface;
use Packio\Source\Domain\Service\SourceAuthorizationStrategyResolver;
use Packio\Source\Infrastructure\Handler\SourceAuthorizationStoreHandler;
use Packio\Source\Infrastructure\Request\ProviderAuthorizationRequest;
use PackioTest\Unit\Application\Middleware\TestInertia;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sirix\InertiaPsr15\Middleware\InertiaMiddleware;
use Throwable;

#[CoversClass(SourceAuthorizationStoreHandler::class)]
#[AllowMockObjectsWithoutExpectations]
final class SourceAuthorizationStoreHandlerTest extends TestCase
{
    #[Test]
    public function successRedirectsToTheSourcesList(): void
    {
        $facade = $this->createStub(SourceApiFacadeInterface::class);
        $facade->method('authorizeProviderInContext')->willReturn(new ProviderAuthorizationDto('auth-1', 'org-1', 'github', 'token', 'active'));

        self::assertSame('/organization/my-org/sources', $this->handler($facade)->handle($this->request())->getHeaderLine('Location'));
    }

    #[Test]
    #[DataProvider('failures')]
    public function failureSetsFieldErrorWithoutErrorToast(Throwable $exception, string $message): void
    {
        $facade = $this->createStub(SourceApiFacadeInterface::class);
        $facade->method('authorizeProviderInContext')->willThrowException($exception);
        $session = new Session([]);
        $inertia = new TestInertia();
        $request = $this->request()->withAttribute(SessionMiddleware::SESSION_ATTRIBUTE, $session)->withAttribute(InertiaMiddleware::INERTIA_ATTRIBUTE, $inertia);

        $response = $this->handler($facade)->handle($request);

        self::assertSame('/organization/my-org/sources', $response->getHeaderLine('Location'));
        self::assertSame([
            'authorization_token' => [$message],
        ], new ValidationRedirectState()->consumeErrors($request));
        self::assertArrayNotHasKey('toasts', $inertia->flash);
    }

    /**
     * @return iterable<string, array{Throwable, string}>
     */
    public static function failures(): iterable
    {
        yield 'generic' => [new RuntimeException('secret detail'), 'Packio could not verify this token. Check that it is valid and has repository read access.'];

        yield 'public' => [new PublicValidationException('Token is expired.'), 'Token is expired.'];
    }

    private function request(): ServerRequest
    {
        return new ServerRequest()
            ->withAttribute(RequestContextAttributes::CURRENT_ORGANIZATION, new OrganizationDto('org-1', 'my-org', 'My Org'))
            ->withAttribute(RequestContextAttributes::ORGANIZATION_ACTOR_CONTEXT, new ActorContext('org-1', 'user-1', 'owner'))
            ->withAttribute(InertiaMiddleware::INERTIA_ATTRIBUTE, new TestInertia())
            ->withAttribute(SessionMiddleware::SESSION_ATTRIBUTE, new Session([]))
            ->withAttribute(
                ProviderAuthorizationRequest::class,
                new ProviderAuthorizationRequest(provider: 'github', authorizationToken: 't'),
            )
        ;
    }

    private function handler(SourceApiFacadeInterface $facade): SourceAuthorizationStoreHandler
    {
        return new SourceAuthorizationStoreHandler(
            $facade,
            new SourceAuthorizationStrategyResolver(),
            new InertiaNotificationMessenger(),
            new SourceProviderMetadataCatalog(),
            new ValidationRedirectState(),
        );
    }
}
