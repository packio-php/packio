<?php

declare(strict_types=1);

namespace Packio\Admin\Infrastructure\Handler;

use Packio\Admin\Infrastructure\Page\AdminStoragePageDataBuilder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Sirix\InertiaPsr15\Middleware\InertiaMiddleware;
use Sirix\Mezzio\Authentication\Attribute\Authenticated;
use Sirix\Mezzio\Rbac\Attribute\Can;
use Sirix\Mezzio\Routing\Attributes\Attribute\Get;

#[Get('/admin/storage', name: 'admin.storage')]
#[Authenticated]
#[Can('admin.access')]
final readonly class AdminStorageHandler implements RequestHandlerInterface
{
    public function __construct(private AdminStoragePageDataBuilder $adminStoragePageDataBuilder) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $inertia = $request->getAttribute(InertiaMiddleware::INERTIA_ATTRIBUTE);

        return $inertia->render('Admin/Storage', $this->adminStoragePageDataBuilder->build($request));
    }
}
