<?php

declare(strict_types=1);

namespace PackioTest\Unit\Application\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sirix\Mezzio\Scheduler\SchedulerConfig;

use function array_merge;
use function dirname;
use function getenv;
use function glob;
use function putenv;

final class SchedulerConfigurationTest extends TestCase
{
    private const array VARIABLES = [
        'MAINTENANCE_INTERVAL_SECONDS',
        'EMAIL_VERIFICATION_CLEANUP_INTERVAL_SECONDS',
        'PASSWORD_RESET_CLEANUP_INTERVAL_SECONDS',
        'WORKER_CLEANUP_INTERVAL_SECONDS',
        'WORKER_CLEANUP_RETENTION_DAYS',
        'WEBHOOK_EVENTS_RETENTION_DAYS',
        'RATE_LIMIT_RETENTION_SECONDS',
        'SOURCE_OAUTH_REFRESH_INTERVAL_SECONDS',
        'SOURCE_OAUTH_REFRESH_LIMIT',
        'SOURCE_OAUTH_REFRESH_PROVIDER',
        'SOURCE_OAUTH_REFRESH_PROVIDER_INSTANCE',
        'SOURCE_OAUTH_REFRESH_ORGANIZATION',
        'SOURCE_OAUTH_REFRESH_BEFORE',
        'SOURCE_OAUTH_REFRESH_IDLE_BEFORE',
        'SOURCE_OAUTH_REFRESH_MINIMUM_INTERVAL',
    ];

    /** @var array<string, false|string> */
    private array $previous = [];

    protected function setUp(): void
    {
        foreach (self::VARIABLES as $name) {
            $this->previous[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $name => $value) {
            putenv(false === $value ? $name : $name . '=' . $value);
        }
    }

    #[Test]
    public function defaultsDeclareTheFullSchedule(): void
    {
        $config = $this->load();

        self::assertSame('UTC', $config['timezone']);
        self::assertSame('data/scheduler', $config['state_dir']);
        self::assertSame($this->defaults(), $config['tasks']);
    }

    #[Test]
    public function eachIntervalChangesOnlyItsOwnTasks(): void
    {
        $maintenance = ['worker:cleanup', 'audit:log:prune', 'sign-in-history:prune', 'update:check', 'rate-limit:cleanup'];

        foreach ([
            'MAINTENANCE_INTERVAL_SECONDS'                => $maintenance,
            'EMAIL_VERIFICATION_CLEANUP_INTERVAL_SECONDS' => ['email-verification:cleanup'],
            'PASSWORD_RESET_CLEANUP_INTERVAL_SECONDS'     => ['password-reset:cleanup'],
        ] as $name => $commands) {
            putenv($name . '=120');
            $expected = $this->defaults();
            foreach ($commands as $command) {
                $expected[$command]['every'] = 120;
            }

            self::assertSame($expected, $this->load()['tasks'], $name);
            putenv($name);
        }
    }

    #[Test]
    #[DataProvider('invalidIntervals')]
    public function invalidIntervalsFallBackToDefaults(string $value): void
    {
        foreach (['MAINTENANCE_INTERVAL_SECONDS', 'EMAIL_VERIFICATION_CLEANUP_INTERVAL_SECONDS', 'PASSWORD_RESET_CLEANUP_INTERVAL_SECONDS', 'SOURCE_OAUTH_REFRESH_INTERVAL_SECONDS'] as $name) {
            putenv($name . '=' . $value);
        }

        self::assertSame($this->defaults(), $this->load()['tasks']);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidIntervals(): iterable
    {
        foreach (['', '0', '-5', 'abc', '1.5'] as $value) {
            yield 'value "' . $value . '"' => [$value];
        }
    }

    #[Test]
    public function validRefreshIntervalReplacesCron(): void
    {
        putenv('SOURCE_OAUTH_REFRESH_INTERVAL_SECONDS=86400');

        $task = $this->load()['tasks']['source:oauth:refresh-maintenance'];

        self::assertSame([
            'every'     => 86400,
            'arguments' => ['--limit', '100'],
        ], $task);
    }

    #[Test]
    public function refreshFiltersAreAddedInOrderWhenNotEmpty(): void
    {
        putenv('SOURCE_OAUTH_REFRESH_LIMIT=7');
        putenv('SOURCE_OAUTH_REFRESH_PROVIDER=github');
        putenv('SOURCE_OAUTH_REFRESH_PROVIDER_INSTANCE=');
        putenv('SOURCE_OAUTH_REFRESH_ORGANIZATION=acme');
        putenv('SOURCE_OAUTH_REFRESH_BEFORE=1 hour');
        putenv('SOURCE_OAUTH_REFRESH_IDLE_BEFORE=');
        putenv('SOURCE_OAUTH_REFRESH_MINIMUM_INTERVAL=5 minutes');

        self::assertSame(
            ['--limit', '7', '--provider=github', '--organization=acme', '--refresh-before=1 hour', '--minimum-refresh-interval=5 minutes'],
            $this->load()['tasks']['source:oauth:refresh-maintenance']['arguments'],
        );

        putenv('SOURCE_OAUTH_REFRESH_PROVIDER_INSTANCE=gitea.example');
        putenv('SOURCE_OAUTH_REFRESH_IDLE_BEFORE=2 days');

        self::assertSame(
            ['--limit', '7', '--provider=github', '--provider-instance=gitea.example', '--organization=acme', '--refresh-before=1 hour', '--idle-before=2 days', '--minimum-refresh-interval=5 minutes'],
            $this->load()['tasks']['source:oauth:refresh-maintenance']['arguments'],
        );
    }

    #[Test]
    public function retentionDaysReachArgumentsUnchangedAndEmptyUsesDefault(): void
    {
        putenv('WORKER_CLEANUP_RETENTION_DAYS=90d');
        putenv('WEBHOOK_EVENTS_RETENTION_DAYS=14');
        $tasks = $this->load()['tasks'];

        self::assertSame(['--days', '90d'], $tasks['worker:cleanup']['arguments']);
        self::assertSame(['--older-than-days', '14'], $tasks['webhook:events:prune']['arguments']);

        putenv('WORKER_CLEANUP_RETENTION_DAYS=');
        putenv('WEBHOOK_EVENTS_RETENTION_DAYS=');
        $tasks = $this->load()['tasks'];

        self::assertSame(['--days', '30'], $tasks['worker:cleanup']['arguments']);
        self::assertSame(['--older-than-days', '30'], $tasks['webhook:events:prune']['arguments']);
    }

    #[Test]
    public function zeroValuesReachArgumentsUnchanged(): void
    {
        putenv('WORKER_CLEANUP_RETENTION_DAYS=0');
        putenv('WEBHOOK_EVENTS_RETENTION_DAYS=0');
        putenv('SOURCE_OAUTH_REFRESH_LIMIT=0');
        $tasks = $this->load()['tasks'];

        self::assertSame(['--days', '0'], $tasks['worker:cleanup']['arguments']);
        self::assertSame(['--older-than-days', '0'], $tasks['webhook:events:prune']['arguments']);
        self::assertSame(['--limit', '0'], $tasks['source:oauth:refresh-maintenance']['arguments']);
    }

    #[Test]
    public function dashPrefixedFilterValueStaysWithItsOption(): void
    {
        putenv('SOURCE_OAUTH_REFRESH_IDLE_BEFORE=-30 days');

        self::assertSame(
            ['--limit', '100', '--idle-before=-30 days'],
            $this->load()['tasks']['source:oauth:refresh-maintenance']['arguments'],
        );
    }

    #[Test]
    public function rateLimitRetentionIsAtLeastOneWeek(): void
    {
        foreach ([
            ''       => '604800',
            '3600'   => '604800',
            'abc'    => '604800',
            '900000' => '900000',
        ] as $value => $expected) {
            putenv('RATE_LIMIT_RETENTION_SECONDS=' . $value);

            self::assertSame(['--retention-seconds', $expected], $this->load()['tasks']['rate-limit:cleanup']['arguments'], 'value ' . $value);
        }
    }

    #[Test]
    public function legacyWorkerCleanupIntervalChangesNothing(): void
    {
        putenv('WORKER_CLEANUP_INTERVAL_SECONDS=60');

        self::assertSame($this->defaults(), $this->load()['tasks']);
    }

    #[Test]
    public function everyScheduledCommandExistsAndPackageAcceptsTheSchedule(): void
    {
        $commands = [];
        foreach (glob(dirname(__DIR__, 4) . '/src/{Common,Application,Module/*}/config/cli.config.php', GLOB_BRACE) ?: [] as $file) {
            $commands = array_merge($commands, (require $file)['laminas-cli']['commands'] ?? []);
        }

        $tasks = new SchedulerConfig([
            'laminas-cli' => [
                'commands' => $commands,
            ],
            'scheduler'   => $this->load(),
        ])->tasks();

        self::assertCount(9, $tasks);
    }

    /** @return array<string, mixed> */
    private function load(): array
    {
        return (require dirname(__DIR__, 4) . '/config/autoload/scheduler.global.php')['scheduler'];
    }

    /** @return array<string, array<string, mixed>> */
    private function defaults(): array
    {
        $hourly = [
            'every' => 3600,
        ];

        return [
            'worker:cleanup'                   => $hourly + [
                'arguments' => ['--days', '30'],
            ],
            'audit:log:prune'                  => $hourly,
            'sign-in-history:prune'            => $hourly,
            'update:check'                     => $hourly,
            'rate-limit:cleanup'               => $hourly + [
                'arguments' => ['--retention-seconds', '604800'],
            ],
            'email-verification:cleanup'       => $hourly,
            'password-reset:cleanup'           => $hourly,
            'source:oauth:refresh-maintenance' => [
                'cron'      => '47 3 * * *',
                'arguments' => ['--limit', '100'],
            ],
            'webhook:events:prune'             => [
                'cron'      => '17 3 * * *',
                'arguments' => ['--older-than-days', '30'],
            ],
        ];
    }
}
