<?php

declare(strict_types=1);

namespace PackioTest\Unit\Application\Infrastructure\Handler;

use Common\Branding\BrandingConfig;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\ServerRequest;
use Packio\Admin\Api\ProjectSettingsApiFacadeInterface;
use Packio\Application\Infrastructure\Handler\RootRedirectHandler;
use Packio\Identity\Api\OAuthApiFacadeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Sirix\InertiaPsr15\Middleware\InertiaMiddleware;
use Sirix\InertiaPsr15\Service\InertiaInterface;

#[CoversClass(RootRedirectHandler::class)]
final class RootRedirectHandlerTest extends TestCase
{
    #[Test]
    #[TestWith([true, true, true])]
    #[TestWith([true, false, false])]
    #[TestWith([false, true, false])]
    public function landingReceivesBrandingAndApiDocsVisibility(bool $docsEnabled, bool $docsPublic, bool $expected): void
    {
        $oauth = $this->createStub(OAuthApiFacadeInterface::class);
        $oauth->method('providerAvailabilities')->willReturn([]);

        $settings = $this->createStub(ProjectSettingsApiFacadeInterface::class);
        $settings->method('booleanValue')->willReturn($docsPublic);

        $inertia = $this->createMock(InertiaInterface::class);
        $inertia->expects(self::once())->method('render')->with('Landing', [
            'product_name'    => 'Acme',
            'tagline'         => 'Acme registry',
            'domain'          => 'registry.example.com',
            'app_base_url'    => 'https://registry.example.com/',
            'oauth_providers' => [],
            'api_docs_public' => $expected,
        ])->willReturn(new EmptyResponse());

        $brandingConfig = new BrandingConfig([
            'product_name' => 'Acme',
            'tagline'      => 'Acme registry',
            'domain'       => 'registry.example.com',
            'app_url'      => 'https://registry.example.com/',
        ]);

        new RootRedirectHandler($oauth, $brandingConfig, $settings, [
            'enabled' => $docsEnabled,
        ])->handle(
            new ServerRequest()->withAttribute(InertiaMiddleware::INERTIA_ATTRIBUTE, $inertia),
        );
    }
}
