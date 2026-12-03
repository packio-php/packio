<?php

declare(strict_types=1);

namespace PackioTest\Unit\Identity\Infrastructure\Support;

use Laminas\Diactoros\ServerRequest;
use Packio\Admin\Api\ProjectSettingsApiFacadeInterface;
use Packio\Application\Security\Http\ClientIpResolverInterface;
use Packio\Identity\Domain\Entity\UserSignIn;
use Packio\Identity\Domain\Repository\UserSignInRepositoryInterface;
use Packio\Identity\Infrastructure\Adapter\Worker\SignInGeolocationJobHandler;
use Packio\Identity\Infrastructure\Support\SignInRecorder;
use Packio\Worker\Api\JobApiFacadeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;

use function mb_strlen;
use function str_repeat;

#[CoversClass(SignInRecorder::class)]
final class SignInRecorderTest extends TestCase
{
    private const string ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';

    #[Test]
    public function itSavesMethodIpAndUserAgent(): void
    {
        $repository = $this->createMock(UserSignInRepositoryInterface::class);
        $repository->expects(self::once())->method('save')->with(self::callback(
            static fn (UserSignIn $signIn): bool => 'user-1' === $signIn->userUuid()
                && 'github' === $signIn->method()
                && '203.0.113.7' === $signIn->ip()
                && 'Firefox' === $signIn->userAgent(),
        ));

        $this->recorder($repository, '203.0.113.7')->record(
            new ServerRequest([
                'HTTP_USER_AGENT' => 'Firefox',
            ]),
            'user-1',
            'github',
        );
    }

    #[Test]
    public function itStoresNullsWhenRequestHasNoIpOrUserAgent(): void
    {
        $repository = $this->createMock(UserSignInRepositoryInterface::class);
        $repository->expects(self::once())->method('save')->with(self::callback(
            static fn (UserSignIn $signIn): bool => null === $signIn->ip() && null === $signIn->userAgent(),
        ));

        $this->recorder($repository, null)->record(new ServerRequest(), 'user-1', SignInRecorder::METHOD_PASSWORD);
    }

    #[Test]
    public function itTruncatesLongUserAgentTo255Characters(): void
    {
        $repository = $this->createMock(UserSignInRepositoryInterface::class);
        $repository->expects(self::once())->method('save')->with(self::callback(
            static fn (UserSignIn $signIn): bool => 255 === mb_strlen((string) $signIn->userAgent()),
        ));

        $this->recorder($repository, null)->record(
            new ServerRequest([
                'HTTP_USER_AGENT' => str_repeat('я', 300),
            ]),
            'user-1',
            SignInRecorder::METHOD_PASSWORD,
        );
    }

    #[Test]
    public function itLogsAndSwallowsSaveFailures(): void
    {
        $repository = $this->createStub(UserSignInRepositoryInterface::class);
        $repository->method('save')->willThrowException(new RuntimeException('db down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $this->recorder($repository, null, logger: $logger)
            ->record(new ServerRequest(), 'user-1', SignInRecorder::METHOD_PASSWORD)
        ;
    }

    #[Test]
    public function itEnqueuesGeolocationForPublicIpWithoutIpInPayload(): void
    {
        $jobs = $this->createMock(JobApiFacadeInterface::class);
        $jobs->expects(self::once())->method('enqueue')->with(
            'system:identity',
            SignInGeolocationJobHandler::TYPE,
            [
                'sign_in_id' => self::ID,
            ],
        );

        $this->recorder($this->identifyingRepository(), '203.0.113.7', $jobs)->record(new ServerRequest(), 'user-1', 'github');
    }

    #[Test]
    #[DataProvider('nonPublicIps')]
    public function itSkipsGeolocationForNonPublicIp(?string $ip): void
    {
        $jobs = $this->createMock(JobApiFacadeInterface::class);
        $jobs->expects(self::never())->method('enqueue');

        $this->recorder($this->identifyingRepository(), $ip, $jobs)->record(new ServerRequest(), 'user-1', 'github');
    }

    /** @return iterable<string, array{null|string}> */
    public static function nonPublicIps(): iterable
    {
        yield 'loopback' => ['127.0.0.1'];

        yield 'private' => ['10.0.0.5'];

        yield 'ipv6 loopback' => ['::1'];

        yield 'none' => [null];
    }

    #[Test]
    public function itSwallowsEnqueueFailuresAndLogsThem(): void
    {
        $jobs = $this->createStub(JobApiFacadeInterface::class);
        $jobs->method('enqueue')->willThrowException(new RuntimeException('queue down'));
        $repository = $this->identifyingRepository();
        $logger     = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('Sign-in geolocation enqueue failed.');

        $this->recorder($repository, '203.0.113.7', $jobs, logger: $logger)->record(new ServerRequest(), 'user-1', 'github');
    }

    #[Test]
    public function itDoesNotEnqueueWhenSaveFails(): void
    {
        $repository = $this->createStub(UserSignInRepositoryInterface::class);
        $repository->method('save')->willThrowException(new RuntimeException('db down'));
        $jobs = $this->createMock(JobApiFacadeInterface::class);
        $jobs->expects(self::never())->method('enqueue');

        $this->recorder($repository, '203.0.113.7', $jobs)->record(new ServerRequest(), 'user-1', 'github');
    }

    #[Test]
    public function itSkipsGeolocationWhenSettingIsOffDespiteDefaultOn(): void
    {
        $jobs = $this->createMock(JobApiFacadeInterface::class);
        $jobs->expects(self::never())->method('enqueue');

        $this->recorder($this->identifyingRepository(), '203.0.113.7', $jobs, setting: false, enabledByDefault: true)
            ->record(new ServerRequest(), 'user-1', 'github')
        ;
    }

    #[Test]
    public function itEnqueuesGeolocationWhenSettingIsOnDespiteDefaultOff(): void
    {
        $jobs = $this->createMock(JobApiFacadeInterface::class);
        $jobs->expects(self::once())->method('enqueue');

        $this->recorder($this->identifyingRepository(), '203.0.113.7', $jobs, setting: true, enabledByDefault: false)
            ->record(new ServerRequest(), 'user-1', 'github')
        ;
    }

    /** Mimics the ORM assigning the identifier on persist. */
    private function identifyingRepository(): UserSignInRepositoryInterface
    {
        $repository = $this->createStub(UserSignInRepositoryInterface::class);
        $repository->method('save')->willReturnCallback(
            static function(UserSignIn $signIn): void {
                $signIn->setIdentifier(Uuid::fromString(self::ID));
            },
        );

        return $repository;
    }

    private function recorder(
        UserSignInRepositoryInterface $repository,
        ?string $ip,
        ?JobApiFacadeInterface $jobs = null,
        ?LoggerInterface $logger = null,
        bool $setting = true,
        bool $enabledByDefault = false,
    ): SignInRecorder {
        return new SignInRecorder(
            $repository,
            $this->ipResolver($ip),
            $logger ?? $this->createStub(LoggerInterface::class),
            $jobs ?? $this->createStub(JobApiFacadeInterface::class),
            $this->settings($setting, $enabledByDefault),
            $enabledByDefault,
        );
    }

    private function settings(bool $value, bool $expectedFallback): ProjectSettingsApiFacadeInterface
    {
        $settings = $this->createStub(ProjectSettingsApiFacadeInterface::class);
        $settings->method('booleanValue')->willReturnCallback(
            static fn (string $key, bool $fallback): bool => ProjectSettingsApiFacadeInterface::SIGN_IN_GEOLOCATION === $key && $fallback === $expectedFallback && $value,
        );

        return $settings;
    }

    private function ipResolver(?string $ip): ClientIpResolverInterface
    {
        $resolver = $this->createStub(ClientIpResolverInterface::class);
        $resolver->method('resolve')->willReturn($ip);

        return $resolver;
    }
}
