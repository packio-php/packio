<?php

declare(strict_types=1);

namespace PackioTest\Unit\Identity\Infrastructure\IpGeo;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Packio\Identity\Infrastructure\IpGeo\IpGeoClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

use function json_encode;
use function str_repeat;
use function time;

final class IpGeoClientTest extends TestCase
{
    private const string IP = '87.110.0.1';

    private MockHandler $mockHandler;

    public function testRequestsTheIpPathAsJsonWithoutAuthorizationWhenNoKey(): void
    {
        $this->client([$this->located([])], 'https://geo.example/')->lookup(self::IP);

        $request = $this->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://geo.example/api/geo-ip/87.110.0.1', (string) $request->getUri());
        self::assertSame('application/json', $request->getHeaderLine('Accept'));
        self::assertFalse($request->hasHeader('Authorization'));
    }

    public function testSendsTheApiKeyAsBearerToken(): void
    {
        $this->client([$this->located([])], apiKey: 'secret-key')->lookup(self::IP);

        self::assertSame('Bearer secret-key', $this->lastRequest()->getHeaderLine('Authorization'));
    }

    public function testBlankApiKeySendsNoAuthorization(): void
    {
        $this->client([$this->located([])], apiKey: '  ')->lookup(self::IP);

        self::assertFalse($this->lastRequest()->hasHeader('Authorization'));
    }

    public function testMapsTheFullContractResponse(): void
    {
        $ipGeoLookup = $this->client([$this->located([
            'Continent'    => 'Europe',
            'Country code' => 'LV',
            'Country name' => 'Latvia',
            'City'         => 'Riga',
            'Region'       => 'Riga',
            'ISP'          => 'SIA Tet',
            'ASN'          => '12578',
            'Timezone'     => 'Europe/Riga',
        ])])->lookup(self::IP);

        self::assertSame([
            'country_code' => 'LV',
            'country'      => 'Latvia',
            'region'       => 'Riga',
            'city'         => 'Riga',
            'isp'          => 'SIA Tet',
            'asn'          => '12578',
        ], $ipGeoLookup->geolocation());
        self::assertNull($ipGeoLookup->retryAfterSeconds());
        self::assertFalse($ipGeoLookup->isUnauthorized());
    }

    /**
     * @param array<string, mixed>  $location
     * @param array<string, string> $expected
     */
    #[DataProvider('fieldRules')]
    public function testAppliesFieldRules(array $location, array $expected): void
    {
        self::assertSame($expected, $this->client([$this->located($location)])->lookup(self::IP)->geolocation());
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, string>}> */
    public static function fieldRules(): iterable
    {
        yield 'organization when no ISP' => [[
            'Organization' => 'Tet Org',
        ], [
            'isp' => 'Tet Org',
        ]];

        yield 'ISP wins over organization' => [[
            'ISP'          => 'SIA Tet',
            'Organization' => 'Tet Org',
        ], [
            'isp' => 'SIA Tet',
        ]];

        yield 'numeric ASN' => [[
            'ASN' => 12578,
        ], [
            'asn' => '12578',
        ]];

        yield 'ASN with prefix' => [[
            'ASN' => 'AS12578',
        ], [
            'asn' => '12578',
        ]];

        yield 'ASN not digits' => [[
            'ASN' => 'unknown',
        ], []];

        yield 'lowercase country code' => [[
            'Country code' => 'lv',
        ], []];

        yield 'three letter country code' => [[
            'Country code' => 'LVA',
        ], []];

        yield 'long string truncated' => [[
            'City' => str_repeat('a', 300),
        ], [
            'city' => str_repeat('a', 255),
        ]];

        yield 'empty and non-string values dropped' => [[
            'City'         => '  ',
            'Region'       => 5,
            'Country name' => ['Latvia'],
            'ISP'          => null,
        ], []];
    }

    public function testEmptyLocationIsLocatedWithoutData(): void
    {
        self::assertSame([], $this->client([$this->located([])])->lookup(self::IP)->geolocation());
    }

    public function testUnauthorized(): void
    {
        $ipGeoLookup = $this->client([new Response(401, [
            'Content-Type' => 'application/problem+json',
        ], '{"title":"Unauthorized"}')], apiKey: 'bad')->lookup(self::IP);

        self::assertTrue($ipGeoLookup->isUnauthorized());
        self::assertNull($ipGeoLookup->geolocation());
    }

    /** @param array<string, string> $headers */
    #[DataProvider('rateLimits')]
    public function testRateLimited(array $headers, ?int $resetOffset, int $expectedMin, int $expectedMax): void
    {
        if (null !== $resetOffset) {
            $headers['X-RateLimit-Reset'] = (string) (time() + $resetOffset);
        }
        $seconds = $this->client([new Response(429, $headers)])->lookup(self::IP)->retryAfterSeconds();

        self::assertNotNull($seconds);
        self::assertGreaterThanOrEqual($expectedMin, $seconds);
        self::assertLessThanOrEqual($expectedMax, $seconds);
    }

    /** @return iterable<string, array{array<string, string>, null|int, int, int}> */
    public static function rateLimits(): iterable
    {
        yield 'retry-after' => [[
            'Retry-After' => '37',
        ], 500, 37, 37];

        yield 'rate limit reset' => [[], 120, 115, 120];

        yield 'reset in the past' => [[], -30, 1, 1];

        yield 'non-numeric retry-after falls through' => [[
            'Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT',
        ], 120, 115, 120];

        yield 'no headers' => [[], null, 60, 60];
    }

    public function testMalformedBaseUrlThrowsAFixedMessageWithoutTheIp(): void
    {
        try {
            $this->client([], 'http://:80')->lookup(self::IP);
            self::fail('Expected an exception.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('IP geolocation lookup failed.', $runtimeException->getMessage());
        }
    }

    public function testNonIpInputIsRejectedWithoutARequest(): void
    {
        $client = $this->client([]);

        try {
            $client->lookup('87.110.0.1/../admin');
            self::fail('Expected an exception.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('IP geolocation lookup failed.', $runtimeException->getMessage());
        }
    }

    public function testIpv6ResponseIsMatchedByNormalizedAddress(): void
    {
        $ip = '2a00:1450:4001:0829:0000:0000:0000:200e';
        $this->client([new Response(200, [], (string) json_encode([
            'ip'       => '2A00:1450:4001:829::200E',
            'location' => (object) [],
        ]))])->lookup($ip);

        // ip-geo.info does not decode %3A, so IPv6 colons must stay literal in the path.
        self::assertSame('/api/geo-ip/' . $ip, $this->lastRequest()->getUri()->getPath());
    }

    #[DataProvider('failures')]
    public function testFailuresThrowAFixedMessage(Response|Throwable $outcome): void
    {
        try {
            $this->client([$outcome], apiKey: 'secret-key')->lookup(self::IP);
            self::fail('Expected an exception.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('IP geolocation lookup failed.', $runtimeException->getMessage());
        }
    }

    /** @return iterable<string, array{Response|Throwable}> */
    public static function failures(): iterable
    {
        yield 'server error' => [new Response(500, [], 'boom 87.110.0.1')];

        yield 'unprocessable' => [new Response(422, [], '{"detail":"bad ip"}')];

        yield 'not json' => [new Response(200, [], '<html>')];

        yield 'missing location' => [new Response(200, [], '{"ip":"87.110.0.1"}')];

        yield 'other ip' => [new Response(200, [], '{"ip":"1.1.1.1","location":{}}')];

        yield 'connect error' => [new ConnectException('cannot reach 87.110.0.1', new Request('GET', 'https://ip-geo.info'))];
    }

    /** @param list<ResponseInterface|Throwable> $queue */
    private function client(array $queue, string $baseUrl = 'https://ip-geo.info', string $apiKey = ''): IpGeoClient
    {
        $this->mockHandler = new MockHandler($queue);

        return new IpGeoClient(new Client([
            'handler' => HandlerStack::create($this->mockHandler),
        ]), $baseUrl, $apiKey);
    }

    private function lastRequest(): RequestInterface
    {
        $request = $this->mockHandler->getLastRequest();
        self::assertNotNull($request);

        return $request;
    }

    /** @param array<string, mixed> $location */
    private function located(array $location): Response
    {
        return new Response(200, [
            'Content-Type' => 'application/json',
        ], (string) json_encode([
            'ip'       => self::IP,
            'location' => (object) $location,
        ]));
    }
}
