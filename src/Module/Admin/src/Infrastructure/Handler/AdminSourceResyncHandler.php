<?php

declare(strict_types=1);

namespace Packio\Admin\Infrastructure\Handler;

use Common\Logging\SafeExceptionContext;
use Laminas\Diactoros\Response\RedirectResponse;
use Packio\Admin\Infrastructure\Http\AdminReturnUrl;
use Packio\Application\Inertia\InertiaNotificationMessenger;
use Packio\Application\Infrastructure\Http\RequestContextAttributes;
use Packio\Application\Infrastructure\Http\RouteAttributes;
use Packio\Audit\Api\AuditApiFacadeInterface;
use Packio\Organization\Api\OrganizationApiFacadeInterface;
use Packio\Shared\Api\Dto\OrganizationDto;
use Packio\Source\Api\Dto\SourceDto;
use Packio\Source\Api\SourceApiFacadeInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Sirix\Mezzio\Authentication\Attribute\Authenticated;
use Sirix\Mezzio\Rbac\Attribute\Can;
use Sirix\Mezzio\Routing\Attributes\Attribute\Post;
use Throwable;

#[Post('/admin/sources/:sourceId/resync', name: 'admin.sources.resync')]
#[Authenticated]
#[Can('admin.access')]
final readonly class AdminSourceResyncHandler implements RequestHandlerInterface
{
    public function __construct(
        private OrganizationApiFacadeInterface $organizationApiFacade,
        private SourceApiFacadeInterface $sourceApiFacade,
        private AuditApiFacadeInterface $auditApiFacade,
        private LoggerInterface $logger,
        private InertiaNotificationMessenger $inertiaNotificationMessenger,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $redirectResponse = new RedirectResponse(AdminReturnUrl::from($request, '/admin/sources'));

        $sourceId     = RouteAttributes::uuid($request, 'sourceId');
        $source       = '' === $sourceId ? null : $this->sourceApiFacade->findSource($sourceId);
        $organization = $source instanceof SourceDto ? $this->organizationApiFacade->findOrganization($source->organizationId) : null;
        if (! $source instanceof SourceDto || ! $organization instanceof OrganizationDto) {
            $this->inertiaNotificationMessenger->flash($request, 'error', 'Source not found.');

            return $redirectResponse;
        }

        if (! $source->active || $source->archived || 'deleting' === $source->status || 'deleting' === $organization->status) {
            $this->inertiaNotificationMessenger->flash($request, 'error', 'Only active sources can be re-synced.');

            return $redirectResponse;
        }

        $adminUserId = RequestContextAttributes::currentUserId($request) ?? '';
        $context     = [
            'admin_user_id'   => $adminUserId,
            'source_id'       => $source->id,
            'organization_id' => $source->organizationId,
        ];

        try {
            if (null !== $this->sourceApiFacade->activeSourceSyncStatus($source->id, $source->organizationId)) {
                $this->inertiaNotificationMessenger->toast($request, 'info', 'A sync is already queued or running.');

                return $redirectResponse;
            }

            $this->sourceApiFacade->scheduleSourceSync($source->id, $source->organizationId, 5);
        } catch (Throwable $exception) {
            $this->logger->error('Admin source re-sync could not be scheduled.', SafeExceptionContext::exception($exception) + $context);
            $this->inertiaNotificationMessenger->flash($request, 'error', 'Unable to schedule re-sync.');

            return $redirectResponse;
        }

        $this->auditApiFacade->record(
            event: 'source.resync.requested_by_admin',
            context: $context,
            organizationId: $source->organizationId,
            sourceId: $source->id,
            actorId: $adminUserId,
        );
        $this->inertiaNotificationMessenger->flash($request, 'success', 'Re-sync scheduled.');

        return $redirectResponse;
    }
}
