<?php

declare(strict_types=1);

namespace PackioTest\Unit\Publication\Infrastructure\Composer;

use Composer\IO\BufferIO;
use Packio\Publication\Infrastructure\Composer\ComposerReleaseDateResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

use function sys_get_temp_dir;

// resolve() clones over the network, so the host-selection helpers are checked directly.
#[CoversClass(ComposerReleaseDateResolver::class)]
final class ComposerReleaseDateResolverTest extends TestCase
{
    public function testGiteaRepositoryUrlPointsToGiteaCom(): void
    {
        self::assertSame('https://gitea.com/o/r', $this->call('repositoryUrl', [
            'provider'   => 'gitea',
            'owner'      => 'o',
            'repository' => 'r',
        ]));
    }

    public function testUnknownProviderHasNoRepositoryUrl(): void
    {
        $this->expectException(RuntimeException::class);

        $this->call('repositoryUrl', [
            'provider'   => 'gitea_self_hosted',
            'owner'      => 'o',
            'repository' => 'r',
        ]);
    }

    public function testGiteaTokenIsBoundToGiteaComOnly(): void
    {
        $bufferIO = new BufferIO();
        $this->call('configureAuthentication', $bufferIO, [
            'provider' => 'gitea',
        ], 'tok');

        self::assertSame([
            'username' => 'tok',
            'password' => 'x-oauth-basic',
        ], $bufferIO->getAuthentication('gitea.com'));
        self::assertFalse($bufferIO->hasAuthentication('codeberg.org'));
    }

    public function testCodebergTokenStaysOnCodebergOrg(): void
    {
        $bufferIO = new BufferIO();
        $this->call('configureAuthentication', $bufferIO, [
            'provider' => 'codeberg',
        ], 'tok');

        self::assertTrue($bufferIO->hasAuthentication('codeberg.org'));
        self::assertFalse($bufferIO->hasAuthentication('gitea.com'));
    }

    public function testUnknownProviderGetsNoToken(): void
    {
        $bufferIO = new BufferIO();
        $this->call('configureAuthentication', $bufferIO, [
            'provider' => 'svn',
        ], 'tok');

        self::assertSame([], $bufferIO->getAuthentications());
    }

    public function testConfigTreatsGiteaComAsForgejoDomain(): void
    {
        $config = $this->call('config', new BufferIO(), 'https://gitea.com/o/r', sys_get_temp_dir());

        self::assertSame(['codeberg.org', 'gitea.com'], $config->get('forgejo-domains'));
    }

    private function call(string $method, mixed ...$args): mixed
    {
        return new ReflectionMethod(ComposerReleaseDateResolver::class, $method)->invoke(new ComposerReleaseDateResolver(), ...$args);
    }
}
