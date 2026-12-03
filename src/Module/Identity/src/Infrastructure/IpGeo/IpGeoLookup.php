<?php

declare(strict_types=1);

namespace Packio\Identity\Infrastructure\IpGeo;

/** Outcome of one ip-geo.info lookup: a place, a rate limit, or a rejected API key. */
final readonly class IpGeoLookup
{
    /** @param null|array<string, string> $geolocation */
    private function __construct(
        private ?array $geolocation,
        private ?int $retryAfterSeconds,
    ) {}

    /** @param array<string, string> $geolocation */
    public static function located(array $geolocation): self
    {
        return new self($geolocation, null);
    }

    public static function rateLimited(int $seconds): self
    {
        return new self(null, $seconds);
    }

    public static function unauthorized(): self
    {
        return new self(null, null);
    }

    /** @return null|array<string, string> null unless located */
    public function geolocation(): ?array
    {
        return $this->geolocation;
    }

    /** @return null|int seconds to wait when rate limited */
    public function retryAfterSeconds(): ?int
    {
        return $this->retryAfterSeconds;
    }

    public function isUnauthorized(): bool
    {
        return null === $this->geolocation && null === $this->retryAfterSeconds;
    }
}
