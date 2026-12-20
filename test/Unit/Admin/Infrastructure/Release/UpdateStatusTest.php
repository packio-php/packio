<?php

declare(strict_types=1);

namespace PackioTest\Unit\Admin\Infrastructure\Release;

use Packio\Admin\Api\ProjectSettingsApiFacadeInterface;
use Packio\Admin\Domain\Entity\ProjectSetting;
use Packio\Admin\Domain\Repository\ProjectSettingRepositoryInterface;
use Packio\Admin\Infrastructure\Cli\UpdateCheckCommand;
use Packio\Admin\Infrastructure\Release\UpdateStatus;
use Packio\Application\Release\AppReleaseVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_values;
use function file_put_contents;
use function json_encode;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

#[CoversClass(UpdateStatus::class)]
final class UpdateStatusTest extends TestCase
{
    private const string CHECKED_AT = '2026-12-20T10:00:00+00:00';

    #[Test]
    public function disabledHidesStoredResult(): void
    {
        self::assertSame(
            [
                'status'     => 'disabled',
                'installed'  => '0.10.3',
                'latest'     => null,
                'checked_at' => null,
            ],
            $this->read('0.10.3', 'v0.10.3', $this->stored('0.11.0'), false),
        );
    }

    #[Test]
    public function disabledWinsOverEmptyTag(): void
    {
        self::assertSame(
            [
                'status'     => 'disabled',
                'installed'  => '0.0.1-dev.4',
                'latest'     => null,
                'checked_at' => null,
            ],
            $this->read('0.0.1-dev.4', '', $this->stored('0.11.0'), false),
        );
    }

    #[Test]
    public function emptyTagWithoutResultIsUnknownWithoutLatest(): void
    {
        self::assertSame(
            [
                'status'     => 'unknown',
                'installed'  => '0.0.1-dev.4',
                'latest'     => null,
                'checked_at' => null,
            ],
            $this->read('0.0.1-dev.4', '', null),
        );
    }

    #[Test]
    public function buildWithoutTagIsUnknown(): void
    {
        self::assertSame(
            [
                'status'     => 'unknown',
                'installed'  => '0.0.1-dev.4',
                'latest'     => '0.11.0',
                'checked_at' => self::CHECKED_AT,
            ],
            $this->read('0.0.1-dev.4', '', $this->stored('0.11.0')),
        );
    }

    #[Test]
    public function missingResultIsNotChecked(): void
    {
        self::assertSame(
            [
                'status'     => 'not_checked',
                'installed'  => '0.10.3',
                'latest'     => null,
                'checked_at' => null,
            ],
            $this->read('0.10.3', 'v0.10.3', null),
        );
    }

    #[Test]
    #[DataProvider('versionPairs')]
    public function comparesInstalledWithLatest(string $installed, string $latest, string $status): void
    {
        $result = $this->read($installed, 'v0.0.0', $this->stored($latest));

        self::assertSame($status, $result['status']);
        self::assertSame($installed, $result['installed']);
        self::assertSame($latest, $result['latest']);
        self::assertSame(self::CHECKED_AT, $result['checked_at']);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function versionPairs(): iterable
    {
        yield 'lower minor'            => ['0.9.9', '0.10.0', 'update_available'];

        yield 'dev after older tag'    => ['0.10.4-dev.3', '0.10.3', 'up_to_date'];

        yield 'dev before release'     => ['0.11.0-dev.5', '0.11.0', 'update_available'];

        yield 'stable with sha suffix' => ['0.11.0+abc1234', '0.11.0', 'up_to_date'];

        yield 'older with sha suffix'  => ['0.10.3+abc1234', '0.11.0', 'update_available'];

        yield 'equal'                  => ['0.11.0', '0.11.0', 'up_to_date'];

        yield 'newer than latest'      => ['0.12.0', '0.11.0', 'up_to_date'];
    }

    #[Test]
    #[DataProvider('brokenValues')]
    public function brokenStoredValueIsNotChecked(string $value): void
    {
        self::assertSame(
            [
                'status'     => 'not_checked',
                'installed'  => '0.10.3',
                'latest'     => null,
                'checked_at' => null,
            ],
            $this->read('0.10.3', 'v0.10.3', $value),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function brokenValues(): iterable
    {
        yield 'not json'          => ['nope'];

        yield 'json scalar'       => ['"0.11.0"'];

        yield 'missing time'      => ['{"version":"0.11.0"}'];

        yield 'missing version'   => ['{"checked_at":"2026-12-20T10:00:00+00:00"}'];

        yield 'version not string' => ['{"version":11,"checked_at":"2026-12-20T10:00:00+00:00"}'];

        yield 'version with v'    => ['{"version":"v0.11.0","checked_at":"2026-12-20T10:00:00+00:00"}'];

        yield 'two part version'  => ['{"version":"0.11","checked_at":"2026-12-20T10:00:00+00:00"}'];

        yield 'time not string'   => ['{"version":"0.11.0","checked_at":20261220}'];

        yield 'unparsable time'   => ['{"version":"0.11.0","checked_at":"yesterday"}'];
    }

    /**
     * @return array{status: string, installed: string, latest: null|string, checked_at: null|string}
     */
    private function read(string $version, string $tag, ?string $stored, bool $enabled = true): array
    {
        $path = tempnam(sys_get_temp_dir(), 'packio-release-');
        self::assertIsString($path);
        file_put_contents($path, json_encode([
            'version' => $version,
            'tag'     => $tag,
        ], JSON_THROW_ON_ERROR));

        $repository = new class implements ProjectSettingRepositoryInterface {
            /** @var array<string, ProjectSetting> */
            public array $items = [];

            public function save(ProjectSetting $projectSetting): ProjectSetting
            {
                return $this->items[$projectSetting->key()] = $projectSetting;
            }

            public function findByKey(string $key): ?ProjectSetting
            {
                return $this->items[$key] ?? null;
            }

            public function findAll(array $scope = [], array $orderBy = []): array
            {
                return array_values($this->items);
            }
        };
        if (null !== $stored) {
            $repository->save(ProjectSetting::put(UpdateCheckCommand::STORAGE_KEY, $stored));
        }

        $settings = new readonly class($enabled) implements ProjectSettingsApiFacadeInterface {
            public function __construct(private bool $enabled) {}

            public function registrationOpen(): bool
            {
                return true;
            }

            public function booleanValue(string $key, bool $fallback): bool
            {
                return ProjectSettingsApiFacadeInterface::UPDATE_CHECK === $key ? $this->enabled : $fallback;
            }

            public function overrideValue(string $key): string
            {
                return 'inherit';
            }

            public function settingsPayload(): array
            {
                return [
                    'definitions' => [],
                    'values'      => [],
                ];
            }

            public function updateOverrides(array $values, ?string $updatedByUserId = null): void {}
        };

        try {
            return new UpdateStatus(
                new AppReleaseVersion([
                    'release' => [
                        'file' => $path,
                    ],
                ]),
                $repository,
                $settings,
                true,
            )->toArray();
        } finally {
            unlink($path);
        }
    }

    private function stored(string $version): string
    {
        return (string) json_encode([
            'version'    => $version,
            'checked_at' => self::CHECKED_AT,
        ]);
    }
}
