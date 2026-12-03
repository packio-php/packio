<?php

declare(strict_types=1);

namespace PackioTest\Unit\Identity\Infrastructure\Adapter\Worker;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Packio\Admin\Api\ProjectSettingsApiFacadeInterface;
use Packio\Identity\Domain\Entity\UserSignIn;
use Packio\Identity\Infrastructure\Adapter\Worker\SignInGeolocationJobHandler;
use Packio\Identity\Infrastructure\IpGeo\IpGeoClient;
use Packio\Worker\Api\Job\JobLoggerInterface;
use Packio\Worker\Api\Job\JobResult;
use PackioTest\Support\Fake\RecordingUserSignInRepository;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Throwable;

use function json_encode;

final class SignInGeolocationJobHandlerTest extends TestCase
{
    private const string SIGN_IN_ID = '0193a000-0000-7000-8000-000000000001';

    private const string IP = '87.110.0.1';

    private RecordingUserSignInRepository $recordingUserSignInRepository;

    private MockHandler $mockHandler;

    protected function setUp(): void
    {
        $this->recordingUserSignInRepository = new RecordingUserSignInRepository();
        $this->mockHandler                   = new MockHandler();
    }

    public function testStoresTheLocatedPlace(): void
    {
        $userSignIn = $this->storeSignIn(self::IP);

        $jobResult = $this->handle([
            new Response(200, [], (string) json_encode([
                'ip'       => self::IP,
                'location' => [
                    'Country code' => 'LV',
                    'City'         => 'Riga',
                ],
            ]))]);

        self::assertTrue($jobResult->isSuccess());
        self::assertSame([
            'country_code' => 'LV',
            'city'         => 'Riga',
        ], $userSignIn->geolocation());
        self::assertSame([$userSignIn], $this->recordingUserSignInRepository->saved);
    }

    public function testDisabledSettingSkipsEverything(): void
    {
        $this->storeSignIn(self::IP);
        $projectSettings = $this->createMock(ProjectSettingsApiFacadeInterface::class);
        $projectSettings->expects(self::once())->method('booleanValue')
            ->with(ProjectSettingsApiFacadeInterface::SIGN_IN_GEOLOCATION, true)
            ->willReturn(false)
        ;

        $jobResult = $this->handle([], projectSettings: $projectSettings, enabledByDefault: true);

        self::assertTrue($jobResult->isSuccess());
        self::assertNull($this->mockHandler->getLastRequest());
        self::assertSame([], $this->recordingUserSignInRepository->saved);
    }

    public function testMissingSignInSucceedsWithoutLookup(): void
    {
        $jobResult = $this->handle([]);

        self::assertTrue($jobResult->isSuccess());
        self::assertNull($this->mockHandler->getLastRequest());
    }

    public function testNonPublicOrMissingIpSucceedsWithoutLookup(): void
    {
        foreach (['10.0.0.5', '127.0.0.1', '', null] as $ip) {
            $this->storeSignIn($ip);

            self::assertTrue($this->handle([])->isSuccess());
        }

        self::assertNull($this->mockHandler->getLastRequest());
        self::assertSame([], $this->recordingUserSignInRepository->saved);
    }

    public function testInvalidPayloadFailsWithoutRetry(): void
    {
        foreach ([[], [
            'sign_in_id' => 5,
        ], [
            'sign_in_id' => '',
        ]] as $payload) {
            $jobResult = $this->handle([], payload: $payload);

            self::assertFalse($jobResult->isSuccess());
            self::assertFalse($jobResult->shouldRetry());
            self::assertSame('Invalid sign-in geolocation request.', $jobResult->getErrorMessage());
        }
    }

    public function testClientFailureRetriesWithFixedMessage(): void
    {
        $this->storeSignIn(self::IP);

        $jobResult = $this->handle([new ConnectException('cannot reach ' . self::IP, new Request('GET', 'https://ip-geo.info'))]);

        self::assertFalse($jobResult->isSuccess());
        self::assertTrue($jobResult->shouldRetry());
        self::assertNull($jobResult->deferSeconds());
        self::assertSame('IP geolocation lookup failed.', $jobResult->getErrorMessage());
    }

    public function testRejectedKeyFailsWithoutRetry(): void
    {
        $this->storeSignIn(self::IP);

        $jobResult = $this->handle([new Response(401, [], '{"detail":"bad key"}')]);

        self::assertFalse($jobResult->isSuccess());
        self::assertFalse($jobResult->shouldRetry());
        self::assertSame('IP geolocation API key was rejected.', $jobResult->getErrorMessage());
        self::assertStringNotContainsString('secret-key', $jobResult->getErrorMessage());
    }

    public function testRateLimitDefersWithoutStoringPlace(): void
    {
        $userSignIn = $this->storeSignIn(self::IP);

        $jobResult = $this->handle([
            new Response(429, [
                'Retry-After' => '37',
            ])]);

        self::assertSame(37, $jobResult->deferSeconds());
        self::assertNull($jobResult->getErrorMessage());
        self::assertNull($userSignIn->geolocation());
        self::assertSame([], $this->recordingUserSignInRepository->saved);
    }

    private function storeSignIn(?string $ip): UserSignIn
    {
        $userSignIn = new UserSignIn('user-uuid', 'password', $ip);

        return $this->recordingUserSignInRepository->stored[self::SIGN_IN_ID] = $userSignIn;
    }

    /**
     * @param list<ResponseInterface|Throwable> $responses
     * @param array<string, mixed>              $payload
     */
    private function handle(
        array $responses,
        array $payload = ['sign_in_id' => self::SIGN_IN_ID],
        ?ProjectSettingsApiFacadeInterface $projectSettings = null,
        bool $enabledByDefault = false,
    ): JobResult {
        if (! $projectSettings instanceof ProjectSettingsApiFacadeInterface) {
            $projectSettings = $this->createStub(ProjectSettingsApiFacadeInterface::class);
            $projectSettings->method('booleanValue')->willReturn(true);
        }
        $this->mockHandler->append(...$responses);
        $signInGeolocationJobHandler = new SignInGeolocationJobHandler(
            $projectSettings,
            $enabledByDefault,
            $this->recordingUserSignInRepository,
            new IpGeoClient(new Client([
                'handler' => HandlerStack::create($this->mockHandler),
            ]), 'https://ip-geo.info', 'secret-key'),
        );

        return $signInGeolocationJobHandler->handle($payload, $this->createStub(JobLoggerInterface::class));
    }
}
