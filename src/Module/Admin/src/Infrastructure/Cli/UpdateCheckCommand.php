<?php

declare(strict_types=1);

namespace Packio\Admin\Infrastructure\Cli;

use const DATE_ATOM;

use Cake\Chronos\Chronos;
use Common\Infrastructure\HttpClient\Exception\UpstreamHttpException;
use Common\Infrastructure\HttpClient\UpstreamHttpClient;
use InvalidArgumentException;
use Packio\Admin\Api\ProjectSettingsApiFacadeInterface;
use Packio\Admin\Domain\Entity\ProjectSetting;
use Packio\Admin\Domain\Repository\ProjectSettingRepositoryInterface;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function is_string;
use function json_encode;
use function preg_match;
use function sprintf;

final class UpdateCheckCommand extends Command
{
    public const string STORAGE_KEY = 'system.update_check.latest';

    private const string LATEST_RELEASE_URL = 'https://api.github.com/repos/packio-php/packio/releases/latest';

    public function __construct(
        private readonly UpstreamHttpClient $upstreamHttpClient,
        private readonly ProjectSettingRepositoryInterface $projectSettingRepository,
        private readonly ProjectSettingsApiFacadeInterface $projectSettingsApiFacade,
        private readonly bool $enabledByConfig,
    ) {
        parent::__construct('update:check');
        $this->setDescription('Check GitHub for the latest Packio release and store its version');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (! $this->projectSettingsApiFacade->booleanValue(ProjectSettingsApiFacadeInterface::UPDATE_CHECK, $this->enabledByConfig)) {
            $output->writeln('Update check is disabled.');

            return Command::SUCCESS;
        }

        try {
            $response = $this->upstreamHttpClient->request('GET', self::LATEST_RELEASE_URL, [
                'Accept'     => 'application/vnd.github+json',
                'User-Agent' => 'Packio',
            ]);
            // The safe handler throws InvalidArgumentException (blocked or unresolvable host) and RuntimeException (redirect limit) outside Guzzle's hierarchy.
        } catch (InvalidArgumentException|RuntimeException|UpstreamHttpException) {
            return $this->fail($output, 'request failed');
        }

        if (200 !== $response->statusCode()) {
            return $this->fail($output, 'HTTP ' . $response->statusCode());
        }

        $release = $response->jsonArray();
        $tag     = $release['tag_name'] ?? null;
        if (
            null === $release
            || true === ($release['draft'] ?? false)
            || true === ($release['prerelease'] ?? false)
            || ! is_string($tag)
            || 1 !== preg_match('/\Av(\d{1,9}\.\d{1,9}\.\d{1,9})\z/D', $tag, $matches)
        ) {
            return $this->fail($output, 'unexpected response');
        }

        $value   = (string) json_encode([
            'version'    => $matches[1],
            'checked_at' => Chronos::now('UTC')->format(DATE_ATOM),
        ]);
        $setting = $this->projectSettingRepository->findByKey(self::STORAGE_KEY);
        if (! $setting instanceof ProjectSetting) {
            $setting = ProjectSetting::put(self::STORAGE_KEY, $value);
        } else {
            $setting->updateValue($value);
        }
        $this->projectSettingRepository->save($setting);

        $output->writeln(sprintf('<info>Update check completed.</info> latest=%s', $matches[1]));

        return Command::SUCCESS;
    }

    private function fail(OutputInterface $output, string $reason): int
    {
        $output->writeln('<error>Update check failed: ' . $reason . '</error>');

        return Command::FAILURE;
    }
}
