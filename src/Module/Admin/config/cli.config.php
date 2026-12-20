<?php

declare(strict_types=1);

use Packio\Admin\Infrastructure\Cli\UpdateCheckCommand;

return [
    'laminas-cli' => [
        'commands' => [
            'update:check' => UpdateCheckCommand::class,
        ],
    ],
];
