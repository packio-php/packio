<?php

declare(strict_types=1);

namespace PackioTest\Unit\Identity\Infrastructure\Handler;

use Laminas\Diactoros\ServerRequest;
use Mezzio\Session\SessionInterface;
use Packio\Application\Inertia\ValidationRedirectState;
use Packio\Application\Infrastructure\Http\RequestContextAttributes;
use Packio\Identity\Api\IdentityApiFacadeInterface;
use Packio\Identity\Infrastructure\Handler\RegistryTokenIssueHandler;
use Packio\Identity\Infrastructure\Handler\RegistryTokenRevokeHandler;
use Packio\Identity\Infrastructure\Request\RegistryTokenIssueRequest;
use Packio\Shared\Api\Dto\OrganizationDto;
use Packio\Shared\Domain\Organization\ActorContext;
use PackioTest\Support\Fake\InMemorySession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Sirix\Mezzio\Rbac\Attribute\Can;
use Sirix\Mezzio\Routing\Attributes\Attribute\Post;

#[CoversClass(RegistryTokenIssueHandler::class)]
#[CoversClass(RegistryTokenRevokeHandler::class)]
final class RegistryTokenHandlerTest extends TestCase
{
    #[Test]
    public function issueFailureSetsRegistryTokenFormError(): void
    {
        $session  = new InMemorySession();
        $facade   = $this->createStub(IdentityApiFacadeInterface::class);
        $facade->method('issueRegistryAccessTokenInContext')->willThrowException(new RuntimeException('boom'));
        $request  = new ServerRequest()
            ->withAttribute(SessionInterface::class, $session)
            ->withAttribute(RequestContextAttributes::CURRENT_ORGANIZATION, new OrganizationDto(id: 'org-1', slug: 'acme', name: 'Acme', anonymousAccess: false))
            ->withAttribute(RequestContextAttributes::ORGANIZATION_ACTOR_CONTEXT, new ActorContext('org-1', 'user-1', 'owner'))
            ->withAttribute(RegistryTokenIssueRequest::class, new RegistryTokenIssueRequest('CI'))
        ;

        $validationRedirectState = new ValidationRedirectState();
        $response                = new RegistryTokenIssueHandler($facade, $validationRedirectState)->handle($request);

        self::assertSame('/organization/acme/tokens', $response->getHeaderLine('Location'));
        self::assertSame([
            'registry_token' => ['Unable to create registry token.'],
        ], $validationRedirectState->consumeErrors($request));
    }

    /** @param class-string $handlerClass */
    #[Test]
    #[DataProvider('ownerOnlyHandlerClasses')]
    public function ownerOnlyRoutesUseTokensManagePermissionWithRequestContext(string $handlerClass): void
    {
        $reflectionClass = new ReflectionClass($handlerClass);
        $canAttributes   = $reflectionClass->getAttributes(Can::class);

        self::assertCount(1, $canAttributes);

        /** @var Can $can */
        $can = $canAttributes[0]->newInstance();

        self::assertSame('tokens.manage', $can->permission);
        self::assertSame([
            'organization' => RequestContextAttributes::CURRENT_ORGANIZATION,
            'membership'   => RequestContextAttributes::CURRENT_MEMBERSHIP,
        ], $can->context);
    }

    /** @param class-string $handlerClass */
    #[Test]
    #[DataProvider('ownerOnlyHandlerClasses')]
    public function ownerOnlyRoutesUseRbacWithoutLegacyManageGuard(string $handlerClass): void
    {
        $reflectionClass = new ReflectionClass($handlerClass);
        $postAttributes  = $reflectionClass->getAttributes(Post::class);

        self::assertCount(1, $postAttributes);

        /** @var Post $post */
        $post = $postAttributes[0]->newInstance();

        self::assertNull($post->middleware);
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function ownerOnlyHandlerClasses(): iterable
    {
        yield 'registry token issue' => [RegistryTokenIssueHandler::class];

        yield 'registry token revoke' => [RegistryTokenRevokeHandler::class];
    }
}
