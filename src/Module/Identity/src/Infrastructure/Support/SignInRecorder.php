<?php

declare(strict_types=1);

namespace Packio\Identity\Infrastructure\Support;

use const FILTER_FLAG_NO_PRIV_RANGE;
use const FILTER_FLAG_NO_RES_RANGE;
use const FILTER_VALIDATE_IP;

use Common\Logging\SafeExceptionContext;
use Packio\Admin\Api\ProjectSettingsApiFacadeInterface;
use Packio\Application\Security\Http\ClientIpResolverInterface;
use Packio\Identity\Domain\Entity\UserSignIn;
use Packio\Identity\Domain\Repository\UserSignInRepositoryInterface;
use Packio\Identity\Infrastructure\Adapter\Worker\AuthMailQueueAdapter;
use Packio\Identity\Infrastructure\Adapter\Worker\SignInGeolocationJobHandler;
use Packio\Worker\Api\JobApiFacadeInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function filter_var;
use function mb_substr;

final readonly class SignInRecorder
{
    public const string METHOD_PASSWORD = 'password';

    public function __construct(
        private UserSignInRepositoryInterface $userSignInRepository,
        private ClientIpResolverInterface $clientIpResolver,
        private LoggerInterface $logger,
        private JobApiFacadeInterface $jobApiFacade,
        private ProjectSettingsApiFacadeInterface $projectSettings,
        private bool $enabledByDefault,
    ) {}

    /** A failed history write must never break the sign-in itself. */
    public function record(ServerRequestInterface $serverRequest, string $userId, string $method): void
    {
        $userSignIn = null;

        try {
            $userAgent = (string) ($serverRequest->getServerParams()['HTTP_USER_AGENT'] ?? '');

            $userSignIn = new UserSignIn(
                $userId,
                $method,
                $this->clientIpResolver->resolve($serverRequest),
                '' === $userAgent ? null : mb_substr($userAgent, 0, 255),
            );
            $this->userSignInRepository->save($userSignIn);
        } catch (Throwable $exception) {
            $this->logger->error('Sign-in history record failed.', SafeExceptionContext::forRequest($exception, $serverRequest));

            return;
        }

        try {
            if (
                $this->projectSettings->booleanValue(ProjectSettingsApiFacadeInterface::SIGN_IN_GEOLOCATION, $this->enabledByDefault)
                && false !== filter_var($userSignIn->ip(), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
            ) {
                // The IP stays out of the payload: the jobs table outlives the history window.
                $this->jobApiFacade->enqueue(
                    AuthMailQueueAdapter::SYSTEM_SCOPE,
                    SignInGeolocationJobHandler::TYPE,
                    [
                        'sign_in_id' => $userSignIn->getIdentifier()->toString(),
                    ],
                );
            }
        } catch (Throwable $exception) {
            $this->logger->error('Sign-in geolocation enqueue failed.', SafeExceptionContext::forRequest($exception, $serverRequest));
        }
    }
}
