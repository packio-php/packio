<?php

declare(strict_types=1);

use Packio\Application\Routing\Attribute\RateLimit;
use Packio\Application\Routing\Attribute\ValidateMappedRequest;
use Packio\Rest\Attribute\ApiAudited;
use Packio\Rest\Attribute\ApiAuthenticated;
use Packio\Rest\Attribute\ApiOrganizationContext;
use Packio\Rest\Attribute\ApiScope;
use Sirix\Mezzio\Authentication\Attribute\Authenticated;
use Sirix\Mezzio\Authentication\Attribute\GuestOnly;
use Sirix\Mezzio\Rbac\Attribute\Can;
use Sirix\Mezzio\Valinor\Attribute\MapRequest;

return [
    'routing_attributes' => [
        'classes'                             => [],
        'duplicate_strategy'                  => 'throw', // throw|ignore
        'override_mezzio_routes_list_command' => true,
        // Fixed middleware order, so a misplaced attribute cannot run validation before authentication or permission checks.
        'modifier_priorities'                 => [
            Authenticated::class          => 900,
            GuestOnly::class              => 900,
            ApiAuthenticated::class       => 900,
            ApiScope::class               => 800,
            ApiOrganizationContext::class => 700,
            ApiAudited::class             => 700,
            RateLimit::class              => 600,
            Can::class                    => 500,
            MapRequest::class             => 400,
            ValidateMappedRequest::class  => 300,
        ],
        'route_list'                          => [
            'classic_routes_middleware_display' => 'upstream', // upstream|resolved
        ],
        'discovery'                           => [
            'enabled'  => true,
            'paths'    => ['src'],
            'strategy' => 'psr4', // token|psr4
            'psr4'     => [
                'mappings'          => [
                    'Common'               => 'src/Common/src/',
                    'Packio\Rest'          => 'src/Module/Rest/src/',
                    'Packio\Shared'        => 'src/Module/Shared/src/',
                    'Packio\Access'        => 'src/Module/Access/src/',
                    'Packio\Audit'         => 'src/Module/Audit/src/',
                    'Packio\Webhook'       => 'src/Module/Webhook/src/',
                    'Packio\Source'        => 'src/Module/Source/src/',
                    'Packio\Organization'  => 'src/Module/Organization/src/',
                    'Packio\Identity'      => 'src/Module/Identity/src/',
                    'Packio\Registry'      => 'src/Module/Registry/src/',
                    'Packio\Release'       => 'src/Module/Release/src/',
                    'Packio\Package'       => 'src/Module/Package/src/',
                    'Packio\Admin'         => 'src/Module/Admin/src/',
                    'Packio\Worker'        => 'src/Module/Worker/src/',
                    'Packio\Publication'   => 'src/Module/Publication/src/',
                    'Packio\Application'   => 'src/Application/src/',
                ],
            ],
        ],
        'cache'                               => [
            'enabled' => true,
            'file'    => 'data/cache/mezzio-routing-attributes.php',
        ],
    ],
];
