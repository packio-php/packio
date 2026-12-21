<?php

declare(strict_types=1);

use Sirix\Config\EnvType;

// Empty, zero, negative and non-integer values fall back to the default; this file also loads in web processes and must not throw.
$seconds = static function(string $name, ?int $default) {
    $value = \filter_var(\env($name, '', EnvType::String), FILTER_VALIDATE_INT, [
        'options' => [
            'min_range' => 1,
        ],
    ]);

    return false === $value ? $default : $value;
};

// Retention values reach the commands as given: replacing a bad one could delete more than the operator wanted.
$text = static function(string $name, string $default): string {
    $value = \env($name, '', EnvType::String);

    return '' === $value ? $default : $value;
};

$maintenance = [
    'every' => $seconds('MAINTENANCE_INTERVAL_SECONDS', 3600),
];

$refreshArguments = ['--limit', $text('SOURCE_OAUTH_REFRESH_LIMIT', '100')];
foreach ([
    'SOURCE_OAUTH_REFRESH_PROVIDER'          => '--provider',
    'SOURCE_OAUTH_REFRESH_PROVIDER_INSTANCE' => '--provider-instance',
    'SOURCE_OAUTH_REFRESH_ORGANIZATION'      => '--organization',
    'SOURCE_OAUTH_REFRESH_BEFORE'            => '--refresh-before',
    'SOURCE_OAUTH_REFRESH_IDLE_BEFORE'       => '--idle-before',
    'SOURCE_OAUTH_REFRESH_MINIMUM_INTERVAL'  => '--minimum-refresh-interval',
] as $name => $option) {
    $value = \env($name, '', EnvType::String);
    if ('' !== $value) {
        // One argument: an optional-value option would read a separate value starting with "-" as another option.
        $refreshArguments[] = $option . '=' . $value;
    }
}

$refreshEvery = $seconds('SOURCE_OAUTH_REFRESH_INTERVAL_SECONDS', null);

return [
    'scheduler' => [
        'state_dir' => 'data/scheduler',
        'timezone'  => 'UTC',
        'tasks'     => [
            'worker:cleanup'                   => $maintenance + [
                'arguments' => ['--days', $text('WORKER_CLEANUP_RETENTION_DAYS', '30')],
            ],
            'audit:log:prune'                  => $maintenance,
            'sign-in-history:prune'            => $maintenance,
            'update:check'                     => $maintenance,
            'rate-limit:cleanup'               => $maintenance + [
                'arguments' => [
                    '--retention-seconds',
                    (string) \max(604_800, $seconds('RATE_LIMIT_RETENTION_SECONDS', 604_800)),
                ],
            ],
            'email-verification:cleanup'       => [
                'every' => $seconds('EMAIL_VERIFICATION_CLEANUP_INTERVAL_SECONDS', 3600),
            ],
            'password-reset:cleanup'           => [
                'every' => $seconds('PASSWORD_RESET_CLEANUP_INTERVAL_SECONDS', 3600),
            ],
            'source:oauth:refresh-maintenance' => (null === $refreshEvery ? [
                'cron' => '47 3 * * *',
            ] : [
                'every' => $refreshEvery,
            ])
                + [
                    'arguments' => $refreshArguments,
                ],
            'webhook:events:prune'             => [
                'cron'      => '17 3 * * *',
                'arguments' => ['--older-than-days', $text('WEBHOOK_EVENTS_RETENTION_DAYS', '30')],
            ],
        ],
    ],
];
