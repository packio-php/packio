<?php

declare(strict_types=1);

namespace PackioTest\Unit\Admin\Infrastructure\Cli;

use Common\Infrastructure\HttpClient\HostResolver;
use Common\Infrastructure\HttpClient\OutboundUrlPolicy;
use Common\Infrastructure\HttpClient\SafeHttpHandler;
use Common\Infrastructure\HttpClient\UpstreamHttpClient;
use Common\Infrastructure\Resource\ResourceLimits;
use Common\Provider\SourceProviderMetadataCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Packio\Admin\Api\ProjectSettingsApiFacadeInterface;
use Packio\Admin\Application\Settings\RuntimeSettingCatalog;
use Packio\Admin\Application\Settings\RuntimeSettingsService;
use Packio\Admin\Domain\Entity\ProjectSetting;
use Packio\Admin\Domain\Repository\ProjectSettingRepositoryInterface;
use Packio\Admin\Infrastructure\Cli\UpdateCheckCommand;
use Packio\Admin\Infrastructure\Facade\ProjectSettingsApiFacade;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Console\Tester\CommandTester;

use function array_diff;
use function array_keys;
use function array_values;
use function json_decode;
use function json_encode;
use function str_repeat;

#[CoversClass(UpdateCheckCommand::class)]
final class UpdateCheckCommandTest extends TestCase
{
    private const string OLD_VALUE = '{"version":"0.9.0","checked_at":"2026-01-01T00:00:00+00:00"}';

    /** @var list<RequestInterface> */
    private array $history = [];

    #[Test]
    public function successStoresLatestVersion(): void
    {
        $repository = $this->repository();
        $tester     = $this->tester($repository, [$this->release('v0.11.0')]);

        self::assertSame(0, $tester->execute([]));
        self::assertSame("Update check completed. latest=0.11.0\n", $tester->getDisplay());

        $setting = $repository->findByKey(UpdateCheckCommand::STORAGE_KEY);
        self::assertNotNull($setting);
        self::assertNull($setting->updatedByUserId());
        $stored = json_decode($setting->value(), true);
        self::assertIsArray($stored);
        self::assertSame('0.11.0', $stored['version']);
        self::assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00\z/', $stored['checked_at']);
    }

    #[Test]
    public function sameVersionRefreshesCheckedAt(): void
    {
        $repository = $this->repository(self::OLD_VALUE);
        $tester     = $this->tester($repository, [$this->release('v0.9.0')]);

        self::assertSame(0, $tester->execute([]));
        $setting = $repository->findByKey(UpdateCheckCommand::STORAGE_KEY);
        self::assertNotNull($setting);
        $stored = json_decode($setting->value(), true);
        self::assertIsArray($stored);
        self::assertSame('0.9.0', $stored['version']);
        self::assertNotSame('2026-01-01T00:00:00+00:00', $stored['checked_at']);
    }

    #[Test]
    public function disabledSettingSkipsRequest(): void
    {
        $repository = $this->repository(self::OLD_VALUE);
        $tester     = $this->tester($repository, [], settingOverride: false);

        self::assertSame(0, $tester->execute([]));
        self::assertSame("Update check is disabled.\n", $tester->getDisplay());
        self::assertSame([], $this->history);
        self::assertSame(self::OLD_VALUE, $repository->findByKey(UpdateCheckCommand::STORAGE_KEY)?->value());
    }

    #[Test]
    public function envFallbackIsUsedWhenSettingIsInherited(): void
    {
        $tester = $this->tester($this->repository(), [], configEnabled: false);

        self::assertSame(0, $tester->execute([]));
        self::assertSame("Update check is disabled.\n", $tester->getDisplay());
        self::assertSame([], $this->history);
    }

    #[Test]
    public function storedOnWinsOverDisabledEnvironment(): void
    {
        $repository = $this->repository();
        $repository->save(ProjectSetting::put(ProjectSettingsApiFacadeInterface::UPDATE_CHECK, 'on'));
        $facade = new ProjectSettingsApiFacade(
            new RuntimeSettingsService($repository, new RuntimeSettingCatalog(new SourceProviderMetadataCatalog())),
            [],
        );
        $tester = $this->tester($repository, [$this->release('v0.11.0')], configEnabled: false, settingsFacade: $facade);

        self::assertSame(0, $tester->execute([]));
        self::assertCount(1, $this->history);
        self::assertStringContainsString('latest=0.11.0', $tester->getDisplay());
    }

    #[Test]
    public function requestHasOnlyContractHeaders(): void
    {
        $this->tester($this->repository(), [$this->release('v0.11.0')])->execute([]);

        self::assertCount(1, $this->history);
        $request = $this->history[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://api.github.com/repos/packio-php/packio/releases/latest', (string) $request->getUri());
        self::assertSame('application/vnd.github+json', $request->getHeaderLine('Accept'));
        self::assertSame('Packio', $request->getHeaderLine('User-Agent'));
        self::assertSame(['Accept', 'User-Agent'], array_values(array_diff(array_keys($request->getHeaders()), ['Host'])));
    }

    #[Test]
    public function unresolvableHostThroughSafeHandlerIsReportedAsFailure(): void
    {
        $resolver = new class extends HostResolver {
            public function resolve(string $host): array
            {
                return [];
            }
        };
        $upstream = new UpstreamHttpClient(new Client([
            'handler' => HandlerStack::create(new SafeHttpHandler(
                new OutboundUrlPolicy([], $resolver),
                static fn (): never => self::fail('Transport must not be reached.'),
            )),
        ]));
        $repository = $this->repository(self::OLD_VALUE);
        $tester     = $this->tester($repository, [], upstreamClient: $upstream);

        self::assertSame(1, $tester->execute([]));
        self::assertSame("Update check failed: request failed\n", $tester->getDisplay());
        self::assertSame(self::OLD_VALUE, $repository->findByKey(UpdateCheckCommand::STORAGE_KEY)?->value());
    }

    /**
     * @param list<mixed> $responses
     */
    #[Test]
    #[DataProvider('failures')]
    public function failureKeepsStoredValue(array $responses, string $reason): void
    {
        $repository = $this->repository(self::OLD_VALUE);
        $tester     = $this->tester($repository, $responses);

        self::assertSame(1, $tester->execute([]));
        self::assertSame('Update check failed: ' . $reason . "\n", $tester->getDisplay());
        self::assertSame(self::OLD_VALUE, $repository->findByKey(UpdateCheckCommand::STORAGE_KEY)?->value());
    }

    /**
     * @return iterable<string, array{list<mixed>, string}>
     */
    public static function failures(): iterable
    {
        $ok = static fn (array $overrides): Response => new Response(200, [], (string) json_encode($overrides + [
            'tag_name' => 'v0.11.0',
        ]));

        yield 'not found'            => [[new Response(404, [], 'secret body')], 'HTTP 404'];

        yield 'rate limited'         => [[new Response(403, [], '{}')], 'HTTP 403'];

        yield 'server error'         => [[new Response(500)], 'HTTP 500'];

        yield 'no content'           => [[new Response(204)], 'HTTP 204'];

        yield 'transport error'      => [[new ConnectException('boom https://api.github.com', new Request('GET', 'https://api.github.com'))], 'request failed'];

        yield 'oversized body'       => [[new Response(200, [], str_repeat('a', new ResourceLimits()->upstreamBytes + 1))], 'request failed'];

        yield 'invalid json'         => [[new Response(200, [], 'not json')], 'unexpected response'];

        yield 'json scalar'          => [[new Response(200, [], '"v0.11.0"')], 'unexpected response'];

        yield 'missing tag'          => [[new Response(200, [], '{}')], 'unexpected response'];

        yield 'tag not string'       => [[
            $ok([
                'tag_name' => 11,
            ])], 'unexpected response'];

        yield 'tag without v'        => [[
            $ok([
                'tag_name' => '0.11.0',
            ])], 'unexpected response'];

        yield 'tag with suffix'      => [[
            $ok([
                'tag_name' => 'v0.11.0-rc.1',
            ])], 'unexpected response'];

        yield 'tag with newline'     => [[
            $ok([
                'tag_name' => "v0.11.0\n",
            ])], 'unexpected response'];

        yield 'tag too long'         => [[
            $ok([
                'tag_name' => 'v0.11.1234567890',
            ])], 'unexpected response'];

        yield 'tag with two parts'   => [[
            $ok([
                'tag_name' => 'v0.11',
            ])], 'unexpected response'];

        yield 'draft'                => [[
            $ok([
                'draft' => true,
            ])], 'unexpected response'];

        yield 'prerelease'           => [[
            $ok([
                'prerelease' => true,
            ])], 'unexpected response'];
    }

    /**
     * @param list<mixed> $responses
     */
    private function tester(
        ProjectSettingRepositoryInterface $repository,
        array $responses,
        ?bool $settingOverride = null,
        bool $configEnabled = true,
        ?UpstreamHttpClient $upstreamClient = null,
        ?ProjectSettingsApiFacadeInterface $settingsFacade = null,
    ): CommandTester {
        $handlerStack = HandlerStack::create(new MockHandler($responses));
        $handlerStack->push(Middleware::mapRequest(function(RequestInterface $request): RequestInterface {
            $this->history[] = $request;

            return $request;
        }));
        $upstream = new UpstreamHttpClient(new Client([
            'handler' => $handlerStack,
        ]));

        $settings = $settingsFacade ?? new readonly class($settingOverride) implements ProjectSettingsApiFacadeInterface {
            public function __construct(private ?bool $override) {}

            public function registrationOpen(): bool
            {
                return true;
            }

            public function booleanValue(string $key, bool $fallback): bool
            {
                return $this->override ?? $fallback;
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

        return new CommandTester(new UpdateCheckCommand($upstream, $repository, $settings, $configEnabled));
    }

    private function release(string $tag): Response
    {
        return new Response(200, [], (string) json_encode([
            'tag_name'   => $tag,
            'draft'      => false,
            'prerelease' => false,
            'name'       => 'ignored',
        ]));
    }

    private function repository(?string $value = null): ProjectSettingRepositoryInterface
    {
        $repository = new class implements ProjectSettingRepositoryInterface {
            /** @var array<string, ProjectSetting> */
            private array $items = [];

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

        if (null !== $value) {
            $repository->save(ProjectSetting::put(UpdateCheckCommand::STORAGE_KEY, $value));
        }

        return $repository;
    }
}
