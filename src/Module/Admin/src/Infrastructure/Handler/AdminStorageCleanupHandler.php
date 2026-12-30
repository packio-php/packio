<?php

declare(strict_types=1);

namespace Packio\Admin\Infrastructure\Handler;

use Common\Logging\SafeExceptionContext;
use Laminas\Diactoros\Response\RedirectResponse;
use Packio\Admin\Infrastructure\Request\AdminStorageCleanupRequest;
use Packio\Application\Inertia\InertiaNotificationMessenger;
use Packio\Application\Infrastructure\Http\RequestContextAttributes;
use Packio\Application\Routing\Attribute\ValidateMappedRequest;
use Packio\Application\Routing\Attribute\ValidationFailed;
use Packio\Application\Routing\Attribute\ValidationNotify;
use Packio\Audit\Api\AuditApiFacadeInterface;
use Packio\Registry\Api\ArchiveStorageMaintenanceApiFacadeInterface;
use Packio\Registry\Api\Dto\ArchiveStorageCleanupStart;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Sirix\Mezzio\Authentication\Attribute\Authenticated;
use Sirix\Mezzio\Rbac\Attribute\Can;
use Sirix\Mezzio\Routing\Attributes\Attribute\Post;
use Sirix\Mezzio\Valinor\Attribute\MapRequest;
use Throwable;

#[Post('/admin/storage/cleanup', name: 'admin.storage.cleanup')]
#[Authenticated]
#[Can('admin.access')]
#[MapRequest(body: AdminStorageCleanupRequest::class)]
#[ValidateMappedRequest(AdminStorageCleanupRequest::class)]
#[ValidationFailed(
    redirectTo: '/admin/storage',
    message: 'Run a new storage check first.',
    notify: ValidationNotify::Flash,
)]
final readonly class AdminStorageCleanupHandler implements RequestHandlerInterface
{
    public function __construct(
        private ArchiveStorageMaintenanceApiFacadeInterface $archiveStorageMaintenanceApiFacade,
        private AuditApiFacadeInterface $auditApiFacade,
        private LoggerInterface $logger,
        private InertiaNotificationMessenger $inertiaNotificationMessenger,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $redirectResponse = new RedirectResponse('/admin/storage');
        $adminUserId      = RequestContextAttributes::currentUserId($request) ?? '';

        /** @var AdminStorageCleanupRequest $form */
        $form = $request->getAttribute(AdminStorageCleanupRequest::class);

        try {
            // Read before the start: a failure here must not leave a started cleanup without its audit event.
            $report = $this->archiveStorageMaintenanceApiFacade->report();
            $start  = $this->archiveStorageMaintenanceApiFacade->startCleanup($form->runId);
        } catch (Throwable $exception) {
            $this->logger->error('Admin storage cleanup could not be started.', SafeExceptionContext::exception($exception) + [
                'admin_user_id' => $adminUserId,
            ]);
            $this->inertiaNotificationMessenger->flash($request, 'error', 'Unable to start the storage cleanup.');

            return $redirectResponse;
        }

        if (ArchiveStorageCleanupStart::AlreadyRunning === $start) {
            $this->inertiaNotificationMessenger->toast($request, 'info', 'A storage operation is already running.');

            return $redirectResponse;
        }

        if (ArchiveStorageCleanupStart::CheckRequired === $start) {
            $this->inertiaNotificationMessenger->flash($request, 'error', 'Run a new storage check first.');

            return $redirectResponse;
        }

        $this->auditApiFacade->record(
            event: 'storage.cleanup.started_by_admin',
            context: [
                'admin_user_id' => $adminUserId,
                'run_id'        => $form->runId,
                'found_count'   => $report->foundCount,
                'found_bytes'   => $report->foundBytes,
            ],
            actorId: $adminUserId,
        );
        $this->inertiaNotificationMessenger->flash($request, 'success', 'Storage cleanup started.');

        return $redirectResponse;
    }
}
