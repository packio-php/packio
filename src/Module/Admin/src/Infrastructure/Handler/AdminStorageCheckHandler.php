<?php

declare(strict_types=1);

namespace Packio\Admin\Infrastructure\Handler;

use Common\Logging\SafeExceptionContext;
use Laminas\Diactoros\Response\RedirectResponse;
use Packio\Application\Inertia\InertiaNotificationMessenger;
use Packio\Application\Infrastructure\Http\RequestContextAttributes;
use Packio\Audit\Api\AuditApiFacadeInterface;
use Packio\Registry\Api\ArchiveStorageMaintenanceApiFacadeInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Sirix\Mezzio\Authentication\Attribute\Authenticated;
use Sirix\Mezzio\Rbac\Attribute\Can;
use Sirix\Mezzio\Routing\Attributes\Attribute\Post;
use Throwable;

#[Post('/admin/storage/check', name: 'admin.storage.check')]
#[Authenticated]
#[Can('admin.access')]
final readonly class AdminStorageCheckHandler implements RequestHandlerInterface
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

        try {
            $runId = $this->archiveStorageMaintenanceApiFacade->startCheck();
        } catch (Throwable $exception) {
            $this->logger->error('Admin storage check could not be started.', SafeExceptionContext::exception($exception) + [
                'admin_user_id' => $adminUserId,
            ]);
            $this->inertiaNotificationMessenger->flash($request, 'error', 'Unable to start the storage check.');

            return $redirectResponse;
        }

        if (null === $runId) {
            $this->inertiaNotificationMessenger->toast($request, 'info', 'A storage operation is already running.');

            return $redirectResponse;
        }

        $this->auditApiFacade->record(
            event: 'storage.check.started_by_admin',
            context: [
                'admin_user_id' => $adminUserId,
                'run_id'        => $runId,
            ],
            actorId: $adminUserId,
        );
        $this->inertiaNotificationMessenger->flash($request, 'success', 'Storage check started.');

        return $redirectResponse;
    }
}
