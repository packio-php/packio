<?php

declare(strict_types=1);

namespace Packio\Identity\Infrastructure\IpGeo;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

use function ctype_digit;
use function filter_var;
use function inet_pton;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function max;
use function mb_substr;
use function preg_match;
use function preg_replace;
use function rtrim;
use function time;
use function trim;

final readonly class IpGeoClient
{
    private const string FAILURE = 'IP geolocation lookup failed.';

    private const int DEFAULT_RETRY_SECONDS = 60;

    /** Response field => stored key, for plain string fields. */
    private const array STRING_FIELDS = [
        'Country name' => 'country',
        'Region'       => 'region',
        'City'         => 'city',
    ];

    public function __construct(
        private ClientInterface $httpClient,
        private string $baseUrl,
        private string $apiKey,
    ) {}

    /** @throws RuntimeException with a fixed message that never carries the IP, key or response body */
    public function lookup(string $ip): IpGeoLookup
    {
        $headers = [
            'Accept' => 'application/json',
        ];
        if ('' !== trim($this->apiKey)) {
            $headers['Authorization'] = 'Bearer ' . trim($this->apiKey);
        }

        // The IP goes into the path unencoded (ip-geo.info does not decode %3A), so only a valid IP may pass.
        if (false === filter_var($ip, FILTER_VALIDATE_IP)) {
            throw new RuntimeException(self::FAILURE);
        }

        try {
            $response = $this->httpClient->request('GET', rtrim($this->baseUrl, '/') . '/api/geo-ip/' . $ip, [
                'headers'     => $headers,
                'http_errors' => false,
            ]);
            // A malformed base URL throws InvalidArgumentException whose message carries the URI, and so the IP.
        } catch (GuzzleException|InvalidArgumentException) {
            throw new RuntimeException(self::FAILURE);
        }

        return match ($response->getStatusCode()) {
            200     => IpGeoLookup::located($this->geolocation($response, $ip)),
            401     => IpGeoLookup::unauthorized(),
            429     => IpGeoLookup::rateLimited($this->retryAfterSeconds($response)),
            default => throw new RuntimeException(self::FAILURE),
        };
    }

    /** @return array<string, string> */
    private function geolocation(ResponseInterface $response, string $ip): array
    {
        try {
            $body = json_decode((string) $response->getBody(), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException(self::FAILURE);
        }
        if (! is_array($body) || ! $this->sameIp($body['ip'] ?? null, $ip) || ! is_array($body['location'] ?? null)) {
            throw new RuntimeException(self::FAILURE);
        }
        $location = $body['location'];

        $geolocation = [];
        $countryCode = $location['Country code'] ?? null;
        if (is_string($countryCode) && 1 === preg_match('/^[A-Z]{2}$/', $countryCode)) {
            $geolocation['country_code'] = $countryCode;
        }

        foreach (self::STRING_FIELDS as $field => $key) {
            $value = $this->text($location[$field] ?? null);
            if (null !== $value) {
                $geolocation[$key] = $value;
            }
        }
        $isp = $this->text($location['ISP'] ?? null) ?? $this->text($location['Organization'] ?? null);
        if (null !== $isp) {
            $geolocation['isp'] = $isp;
        }
        $asn = $location['ASN'] ?? null;
        $asn = is_int($asn) ? (string) $asn : (is_string($asn) ? (string) preg_replace('/^AS/i', '', trim($asn)) : '');
        if ('' !== $asn && ctype_digit($asn)) {
            $geolocation['asn'] = $asn;
        }

        return $geolocation;
    }

    private function sameIp(mixed $responseIp, string $ip): bool
    {
        if (! is_string($responseIp)) {
            return false;
        }
        $expected = @inet_pton($ip);

        return false !== $expected && @inet_pton($responseIp) === $expected;
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = mb_substr(trim($value), 0, 255);

        return '' === $value ? null : $value;
    }

    private function retryAfterSeconds(ResponseInterface $response): int
    {
        $retryAfter = trim($response->getHeaderLine('Retry-After'));
        if ('' !== $retryAfter && ctype_digit($retryAfter)) {
            return max(1, (int) $retryAfter);
        }
        $reset = trim($response->getHeaderLine('X-RateLimit-Reset'));
        if ('' !== $reset && ctype_digit($reset)) {
            return max(1, (int) $reset - time());
        }

        return self::DEFAULT_RETRY_SECONDS;
    }
}
