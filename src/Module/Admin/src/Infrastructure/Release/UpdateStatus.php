<?php

declare(strict_types=1);

namespace Packio\Admin\Infrastructure\Release;

use const DATE_ATOM;

use DateTimeImmutable;
use Packio\Admin\Api\ProjectSettingsApiFacadeInterface;
use Packio\Admin\Domain\Entity\ProjectSetting;
use Packio\Admin\Domain\Repository\ProjectSettingRepositoryInterface;
use Packio\Admin\Infrastructure\Cli\UpdateCheckCommand;
use Packio\Application\Release\AppReleaseVersion;

use function is_array;
use function is_string;
use function json_decode;
use function preg_match;
use function strstr;
use function version_compare;

final readonly class UpdateStatus
{
    public function __construct(
        private AppReleaseVersion $appReleaseVersion,
        private ProjectSettingRepositoryInterface $projectSettingRepository,
        private ProjectSettingsApiFacadeInterface $projectSettingsApiFacade,
        private bool $enabledByConfig,
    ) {}

    /**
     * @return array{status: string, installed: string, latest: null|string, checked_at: null|string}
     */
    public function toArray(): array
    {
        $release   = $this->appReleaseVersion->toArray();
        $installed = $release['version'];
        $enabled   = $this->projectSettingsApiFacade->booleanValue(ProjectSettingsApiFacadeInterface::UPDATE_CHECK, $this->enabledByConfig);
        $stored    = $enabled ? $this->stored() : null;

        $status = match (true) {
            ! $enabled                                                                    => 'disabled',
            '' === $release['tag']                                                        => 'unknown',
            null === $stored                                                              => 'not_checked',
            version_compare(strstr($installed, '+', true) ?: $installed, $stored[0], '<') => 'update_available',
            default                                                                       => 'up_to_date',
        };

        return [
            'status'     => $status,
            'installed'  => $installed,
            'latest'     => $stored[0] ?? null,
            'checked_at' => $stored[1] ?? null,
        ];
    }

    /**
     * @return null|array{string, string} latest version and check time
     */
    private function stored(): ?array
    {
        $setting = $this->projectSettingRepository->findByKey(UpdateCheckCommand::STORAGE_KEY);
        if (! $setting instanceof ProjectSetting) {
            return null;
        }

        $data = json_decode($setting->value(), true);
        if (
            ! is_array($data)
            || ! is_string($data['version'] ?? null)
            || 1 !== preg_match('/\A\d{1,9}\.\d{1,9}\.\d{1,9}\z/D', $data['version'])
            || ! is_string($data['checked_at'] ?? null)
        ) {
            return null;
        }

        if (false === DateTimeImmutable::createFromFormat(DATE_ATOM, $data['checked_at'])) {
            return null;
        }

        return [$data['version'], $data['checked_at']];
    }
}
