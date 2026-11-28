<?php

declare(strict_types=1);

namespace Packio\Identity\Infrastructure\Handler;

use Common\Registry\RegistryProtocolPermissions;
use Laminas\Diactoros\Response\RedirectResponse;
use Packio\Application\Inertia\ValidationRedirectState;
use Packio\Application\Infrastructure\Http\RequestContextAttributes;
use Packio\Application\Routing\Attribute\ValidateMappedRequest;
use Packio\Application\Routing\Attribute\ValidationFailed;
use Packio\Application\Routing\Attribute\ValidationNotify;
use Packio\Identity\Api\IdentityApiFacadeInterface;
use Packio\Identity\Infrastructure\Request\RegistryTokenIssueRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Sirix\InertiaPsr15\Middleware\InertiaMiddleware;
use Sirix\InertiaPsr15\Service\InertiaInterface;
use Sirix\Mezzio\Authentication\Attribute\Authenticated;
use Sirix\Mezzio\Rbac\Attribute\Can;
use Sirix\Mezzio\Routing\Attributes\Attribute\Post;
use Sirix\Mezzio\Valinor\Attribute\MapRequest;
use Throwable;

#[Authenticated]
#[Can('tokens.manage', [
    'organization' => RequestContextAttributes::CURRENT_ORGANIZATION,
    'membership'   => RequestContextAttributes::CURRENT_MEMBERSHIP,
])]
#[Post('/organization/:organization/tokens', name: 'tokens.issue')]
#[MapRequest(body: RegistryTokenIssueRequest::class)]
#[ValidateMappedRequest(RegistryTokenIssueRequest::class)]
#[ValidationFailed(
    redirectTo: '/organization/{organization}/tokens',
    message: 'Invalid request data.',
    notify: ValidationNotify::None,
)]
final readonly class RegistryTokenIssueHandler implements RequestHandlerInterface
{
    public function __construct(
        private IdentityApiFacadeInterface $identityApiFacade,
        private ValidationRedirectState $validationRedirectState,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $organizationDto      = RequestContextAttributes::requireCurrentOrganization($request);
        $actorContext         = RequestContextAttributes::requireCurrentOrganizationActorContext($request);

        /** @var RegistryTokenIssueRequest $form */
        $form = $request->getAttribute(RegistryTokenIssueRequest::class);

        $redirect = new RedirectResponse('/organization/' . $organizationDto->slug . '/tokens');

        try {
            $issuedRegistryAccessTokenDto = $this->identityApiFacade->issueRegistryAccessTokenInContext(
                $actorContext,
                $form->name,
                [RegistryProtocolPermissions::PACKAGES_READ_PRIVATE],
            );
        } catch (Throwable) {
            $this->validationRedirectState->errors($request, [
                'registry_token' => ['Unable to create registry token.'],
            ]);

            return $redirect;
        }

        $inertia = $request->getAttribute(InertiaMiddleware::INERTIA_ATTRIBUTE);
        if ($inertia instanceof InertiaInterface) {
            $inertia->flash('issued_registry_token', [
                'id'    => $issuedRegistryAccessTokenDto->id,
                'name'  => $issuedRegistryAccessTokenDto->name,
                'token' => $issuedRegistryAccessTokenDto->plainTextToken,
            ]);
        }

        return $redirect;
    }
}
