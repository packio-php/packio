<?php

declare(strict_types=1);

namespace PackioTest\Unit\Application\Config;

use Mezzio\Cors\Configuration\ConfigurationInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function dirname;
use function getenv;
use function putenv;

final class EnvironmentConfigTest extends TestCase
{
    /** @var array<string, false|string> */
    private array $previous = [];

    protected function tearDown(): void
    {
        foreach ($this->previous as $name => $value) {
            putenv(false === $value ? $name : $name . '=' . $value);
        }
    }

    #[Test]
    public function numericLookingTextStaysText(): void
    {
        $this->setEnv('OAUTH_GITHUB_CLIENT_ID', '123456');
        $this->setEnv('BRAND_SHORT_NAME', '1.10');

        $config = require dirname(__DIR__, 4) . '/config/autoload/packio.global.php';

        self::assertSame('123456', $config['oauth']['github']['client_id']);
        self::assertSame('1.10', $config['branding']['short_name']);
    }

    #[Test]
    public function listsIgnoreSpacesAndEmptyItems(): void
    {
        $this->setEnv('CORS_ALLOWED_ORIGINS', 'https://a.example, https://b.example,');

        $config = require dirname(__DIR__, 4) . '/config/autoload/cors.global.php';

        self::assertSame(['https://a.example', 'https://b.example'], $config[ConfigurationInterface::CONFIGURATION_IDENTIFIER]['allowed_origins']);
    }

    private function setEnv(string $name, string $value): void
    {
        $this->previous[$name] = getenv($name);
        putenv($name . '=' . $value);
    }
}
