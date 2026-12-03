<?php

declare(strict_types=1);

namespace Packio\Identity\Infrastructure\Adapter\Worker;

use Packio\Admin\Api\ProjectSettingsApiFacadeInterface;
use Packio\Identity\Domain\Entity\UserSignIn;
use Packio\Identity\Domain\Repository\UserSignInRepositoryInterface;
use Packio\Identity\Infrastructure\IpGeo\IpGeoClient;
use Packio\Worker\Api\Job\JobHandlerInterface;
use Packio\Worker\Api\Job\JobLoggerInterface;
use Packio\Worker\Api\Job\JobResult;
use RuntimeException;

use function filter_var;
use function is_string;

/** Looks up where a recorded sign-in IP is and stores the place on the sign-in. */
final readonly class SignInGeolocationJobHandler implements JobHandlerInterface
{
    public const string TYPE = 'identity.sign_in_geolocation';

    public function __construct(
        private ProjectSettingsApiFacadeInterface $projectSettings,
        private bool $enabledByDefault,
        private UserSignInRepositoryInterface $userSignInRepository,
        private IpGeoClient $ipGeoClient,
    ) {}

    /** @param array<string, mixed> $payload */
    public function handle(array $payload, JobLoggerInterface $jobLogger): JobResult
    {
        if (! $this->projectSettings->booleanValue(ProjectSettingsApiFacadeInterface::SIGN_IN_GEOLOCATION, $this->enabledByDefault)) {
            return JobResult::success();
        }

        $signInId = $payload['sign_in_id'] ?? null;
        if (! is_string($signInId) || '' === $signInId) {
            return JobResult::failure('Invalid sign-in geolocation request.', shouldRetry: false);
        }

        $userSignIn = $this->userSignInRepository->findById($signInId);
        $ip         = $userSignIn?->ip();
        if (! $userSignIn instanceof UserSignIn || null === $ip || false === filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return JobResult::success();
        }

        try {
            $ipGeoLookup = $this->ipGeoClient->lookup($ip);
        } catch (RuntimeException) {
            // The worker persists this message: never include the IP, API key or response body.
            return JobResult::failure('IP geolocation lookup failed.');
        }

        $geolocation = $ipGeoLookup->geolocation();
        if (null !== $geolocation) {
            $userSignIn->locate($geolocation);
            $this->userSignInRepository->save($userSignIn);

            return JobResult::success();
        }

        $retryAfter = $ipGeoLookup->retryAfterSeconds();
        if (null !== $retryAfter) {
            return JobResult::deferred($retryAfter);
        }

        if ($ipGeoLookup->isUnauthorized()) {
            return JobResult::failure('IP geolocation API key was rejected.', shouldRetry: false);
        }

        return JobResult::failure('IP geolocation lookup failed.');
    }
}
