<?php

declare(strict_types=1);

namespace Packio\Organization\Infrastructure\Handler;

use Laminas\Diactoros\Response\RedirectResponse;
use Packio\Application\Inertia\InertiaNotificationMessenger;
use Packio\Application\Infrastructure\Http\RequestContextAttributes;
use Packio\Application\Infrastructure\Http\RouteAttributes;
use Packio\Application\Routing\Attribute\ValidateMappedRequest;
use Packio\Application\Routing\Attribute\ValidationFailed;
use Packio\Application\Routing\Attribute\ValidationNotify;
use Packio\Organization\Api\Exception\OrganizationExceptionInterface;
use Packio\Organization\Api\OrganizationApiFacadeInterface;
use Packio\Organization\Infrastructure\Request\OrganizationMemberRemoveRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Sirix\Mezzio\Authentication\Attribute\Authenticated;
use Sirix\Mezzio\Rbac\Attribute\Can;
use Sirix\Mezzio\Routing\Attributes\Attribute\Post;
use Sirix\Mezzio\Valinor\Attribute\MapRequest;

#[Authenticated]
#[Can('organizations.members.manage', [
    'organization' => RequestContextAttributes::CURRENT_ORGANIZATION,
    'membership'   => RequestContextAttributes::CURRENT_MEMBERSHIP,
])]
#[Post('/organization/:organization/members/:memberId/remove', name: 'organization.members.remove')]
#[MapRequest(body: OrganizationMemberRemoveRequest::class)]
#[ValidateMappedRequest(OrganizationMemberRemoveRequest::class)]
#[ValidationFailed(
    redirectTo: '/organization/{organization}/members',
    message: 'Invalid request data.',
    notify: ValidationNotify::Toast,
)]
final readonly class OrganizationMemberRemoveHandler implements RequestHandlerInterface
{
    public function __construct(
        private OrganizationApiFacadeInterface $organizationApiFacade,
        private InertiaNotificationMessenger $inertiaNotificationMessenger
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $organizationDto      = RequestContextAttributes::requireCurrentOrganization($request);
        $actorContext         = RequestContextAttributes::requireCurrentOrganizationActorContext($request);
        $memberId             = RouteAttributes::uuid($request, 'memberId');

        /** @var OrganizationMemberRemoveRequest $form */
        $form = $request->getAttribute(OrganizationMemberRemoveRequest::class);

        try {
            $removed = '' !== $memberId && $this->organizationApiFacade->removeMemberInContext($actorContext, $memberId, $form->revokeTokens);
        } catch (OrganizationExceptionInterface $exception) {
            $this->inertiaNotificationMessenger->flash($request, 'error', $exception->userMessage());

            return new RedirectResponse('/organization/' . $organizationDto->slug . '/members');
        }

        $this->inertiaNotificationMessenger->flash(
            $request,
            $removed ? 'success' : 'error',
            $removed ? 'Organization member removed.' : 'Organization member not found.',
        );

        return new RedirectResponse('/organization/' . $organizationDto->slug . '/members');
    }
}
