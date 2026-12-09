<?php

declare(strict_types=1);

namespace Packio\Source\Infrastructure\Handler;

use Laminas\Diactoros\Response\RedirectResponse;
use Packio\Application\Inertia\InertiaNotificationMessenger;
use Packio\Application\Infrastructure\Http\RequestContextAttributes;
use Packio\Application\Infrastructure\Http\RouteAttributes;
use Packio\Source\Api\Dto\SourceDto;
use Packio\Source\Api\Dto\WebhookRegistrationResultDto;
use Packio\Source\Api\Policy\SourcePolicy;
use Packio\Source\Api\SourceApiFacadeInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Sirix\Mezzio\Authentication\Attribute\Authenticated;
use Sirix\Mezzio\Rbac\Attribute\Can;
use Sirix\Mezzio\Routing\Attributes\Attribute\Post;

#[Authenticated]
#[Can('sources.manage', [
    'organization' => RequestContextAttributes::CURRENT_ORGANIZATION,
    'membership'   => RequestContextAttributes::CURRENT_MEMBERSHIP,
])]
#[Post('/organization/:organization/sources/:sourceId/webhook/rotate', name: 'sources.webhook.rotate')]
final readonly class SourceWebhookRotateHandler implements RequestHandlerInterface
{
    public function __construct(
        private SourceApiFacadeInterface $sourceApiFacade,
        private SourcePolicy $sourcePolicy,
        private InertiaNotificationMessenger $inertiaNotificationMessenger,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $organizationDto      = RequestContextAttributes::requireCurrentOrganization($request);
        $actorContext         = RequestContextAttributes::requireCurrentOrganizationActorContext($request);
        $sourceId             = RouteAttributes::requireString($request, 'sourceId');

        // the redirect keeps the raw route value; only the facade needs a canonical UUID
        $sourceUuid = RouteAttributes::uuid($request, 'sourceId');
        $existing   = '' === $sourceUuid ? null : $this->sourceApiFacade->findSource($sourceUuid);
        $source     = $this->sourcePolicy->belongsToOrganization($existing, $organizationDto)
            ? $this->sourceApiFacade->rotateWebhookSecretInContext($actorContext, $sourceUuid)
            : null;

        [$level, $message] = $source instanceof SourceDto
            ? $this->rotatedMessage($this->sourceApiFacade->reregisterWebhook($source->id))
            : ['error', 'Source not found.'];
        $this->inertiaNotificationMessenger->flash($request, $level, $message);

        return new RedirectResponse('/organization/' . $organizationDto->slug . '/sources/' . $sourceId);
    }

    /**
     * @return array{string, string}
     */
    private function rotatedMessage(?WebhookRegistrationResultDto $webhookRegistrationResultDto): array
    {
        return match (true) {
            ! $webhookRegistrationResultDto instanceof WebhookRegistrationResultDto  => ['success', 'Webhook secret rotated. Update it in the provider webhook settings.'],
            $webhookRegistrationResultDto->success                                   => ['success', 'Webhook secret rotated and the webhook registered again at the upstream provider.'],
            'reauthorization_required' === $webhookRegistrationResultDto->authHealth => ['error', 'Webhook secret rotated, but provider authorization is invalid or expired. Reconnect, then register the webhook again.'],
            default                                                                  => ['error', 'Webhook secret rotated, but the webhook could not be registered again. Register the webhook again or update the secret in the provider webhook settings.'],
        };
    }
}
