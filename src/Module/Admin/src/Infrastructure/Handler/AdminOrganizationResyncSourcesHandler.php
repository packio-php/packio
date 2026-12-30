<?php

declare(strict_types=1);

namespace Packio\Admin\Infrastructure\Handler;

use Common\Logging\SafeExceptionContext;
use Laminas\Diactoros\Response\RedirectResponse;
use Packio\Application\Inertia\InertiaNotificationMessenger;
use Packio\Application\Infrastructure\Http\RequestContextAttributes;
use Packio\Application\Infrastructure\Http\RouteAttributes;
use Packio\Audit\Api\AuditApiFacadeInterface;
use Packio\Organization\Api\OrganizationApiFacadeInterface;
use Packio\Shared\Api\Dto\OrganizationDto;
use Packio\Source\Api\SourceApiFacadeInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Sirix\Mezzio\Authentication\Attribute\Authenticated;
use Sirix\Mezzio\Rbac\Attribute\Can;
use Sirix\Mezzio\Routing\Attributes\Attribute\Post;
use Throwable;

use function sprintf;

#[Post('/admin/organizations/:organizationId/resync-sources', name: 'admin.organizations.resync-sources')]
#[Authenticated]
#[Can('admin.access')]
final readonly class AdminOrganizationResyncSourcesHandler implements RequestHandlerInterface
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
        $organizationId = RouteAttributes::uuid($request, 'organizationId');
        $organization   = '' === $organizationId ? null : $this->organizationApiFacade->findOrganization($organizationId);
        if (! $organization instanceof OrganizationDto) {
            $this->inertiaNotificationMessenger->flash($request, 'error', 'Organization not found.');

            return new RedirectResponse('/admin/organizations');
        }

        $redirectResponse = new RedirectResponse('/admin/organizations/' . $organizationId);
        if ('deleting' === $organization->status) {
            $this->inertiaNotificationMessenger->flash($request, 'error', 'Organization is being deleted.');

            return $redirectResponse;
        }

        $adminUserId = RequestContextAttributes::currentUserId($request) ?? '';
        $queued      = 0;
        $skipped     = 0;
        $failed      = 0;

        // shortcut: runs inside the request, move the loop into a job if organizations reach thousands of sources.
        foreach ($this->sourceApiFacade->sourcesForOrganization($organizationId) as $source) {
            if (! $source->active || $source->archived || 'deleting' === $source->status) {
                ++$skipped;

                continue;
            }

            try {
                if (null !== $this->sourceApiFacade->activeSourceSyncStatus($source->id, $organizationId)) {
                    ++$skipped;

                    continue;
                }

                $this->sourceApiFacade->scheduleSourceSync($source->id, $organizationId);
                ++$queued;
            } catch (Throwable $exception) {
                ++$failed;
                $this->logger->error('Admin organization re-sync could not schedule a source.', SafeExceptionContext::exception($exception) + [
                    'admin_user_id'   => $adminUserId,
                    'source_id'       => $source->id,
                    'organization_id' => $organizationId,
                ]);
            }
        }

        $this->auditApiFacade->record(
            event: 'organization.sources.resync_requested_by_admin',
            context: [
                'admin_user_id'   => $adminUserId,
                'organization_id' => $organizationId,
                'queued'          => $queued,
                'skipped'         => $skipped,
                'failed'          => $failed,
            ],
            organizationId: $organizationId,
            actorId: $adminUserId,
            subjectType: 'organization',
            subjectId: $organizationId,
        );

        if ($failed > 0) {
            $this->inertiaNotificationMessenger->flash($request, 'error', sprintf('Re-sync: %d queued, %d skipped, %d failed.', $queued, $skipped, $failed));
        } elseif (0 === $queued) {
            $this->inertiaNotificationMessenger->toast($request, 'info', sprintf('No sources to re-sync: %d skipped.', $skipped));
        } else {
            $this->inertiaNotificationMessenger->flash($request, 'success', sprintf('Re-sync: %d queued, %d skipped.', $queued, $skipped));
        }

        return $redirectResponse;
    }
}
