<?php

declare(strict_types=1);

namespace PackioTest\Unit\Registry\Application\Storage;

use InvalidArgumentException;
use Packio\Registry\Application\Storage\PackageArchiveKeyGenerator;
use PackioTest\Support\Base\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function str_replace;

final class PackageArchiveKeyGeneratorTest extends UnitTestCase
{
    public function testGeneratesRepmanStyleArchiveKey(): void
    {
        $packageArchiveKeyGenerator = new PackageArchiveKeyGenerator('private');

        self::assertSame(
            'private/org/018fd/dist/acme/tools/1.2.3_3f45abc.zip',
            $packageArchiveKeyGenerator->key('018fd', 'acme/tools', '1.2.3', '3f45abc'),
        );
    }

    public function testPreservesDevMasterEquivalent(): void
    {
        $packageArchiveKeyGenerator = new PackageArchiveKeyGenerator('private');

        self::assertSame(
            'private/org/org-1/dist/acme/tools/dev-master_ref.zip',
            $packageArchiveKeyGenerator->key('org-1', 'acme/tools', '9999999-dev', 'ref'),
        );
    }

    public function testHashesVersionSegmentsWithSlashes(): void
    {
        $packageArchiveKeyGenerator = new PackageArchiveKeyGenerator('private');

        self::assertStringMatchesFormat(
            'private/org/org-1/dist/acme/tools/version-%x_ref.zip',
            $packageArchiveKeyGenerator->key('org-1', 'acme/tools', 'dev-feature/storage', 'ref'),
        );
    }

    public function testGeneratesOrganizationAndPackagePrefixes(): void
    {
        $packageArchiveKeyGenerator = new PackageArchiveKeyGenerator('private');

        self::assertSame(
            'private/org/org-1/dist/',
            $packageArchiveKeyGenerator->organizationDistPrefix('org-1'),
        );
        self::assertSame(
            'private/org/org-1/dist/acme/tools/',
            $packageArchiveKeyGenerator->packageDistPrefix('org-1', 'acme/tools'),
        );
    }

    public function testParsesGeneratedKeysBack(): void
    {
        $organizationId             = '018fd3a2-6c1e-7b3a-9f10-2a4b5c6d7e8f';
        $packageArchiveKeyGenerator = new PackageArchiveKeyGenerator('pri.vate+(x)#');

        self::assertSame('pri.vate+(x)#/org/', $packageArchiveKeyGenerator->organizationsPrefix());

        foreach (['1.2.3', '9999999-dev', 'dev-feature/storage', 'dev-my_branch'] as $version) {
            self::assertSame(
                [
                    'organizationId' => $organizationId,
                    'packageName'    => 'acme/my_tools.php',
                ],
                $packageArchiveKeyGenerator->parse(
                    $packageArchiveKeyGenerator->key($organizationId, 'Acme/My_Tools.php', $version, 'ref'),
                ),
            );
        }
    }

    #[DataProvider('unrecognizedPaths')]
    public function testDoesNotParseForeignPaths(string $path): void
    {
        self::assertNull(new PackageArchiveKeyGenerator('pri.vate')->parse($path));
    }

    /** @return iterable<string, array{string}> */
    public static function unrecognizedPaths(): iterable
    {
        $base = 'pri.vate/org/018fd3a2-6c1e-7b3a-9f10-2a4b5c6d7e8f/dist';

        yield 'organization is not a uuid' => ['pri.vate/org/org-1/dist/acme/tools/1.0_ref.zip'];

        yield 'uppercase organization id' => ['pri.vate/org/018FD3A2-6C1E-7B3A-9F10-2A4B5C6D7E8F/dist/acme/tools/1.0_ref.zip'];

        yield 'organization id in braces' => ['pri.vate/org/{018fd3a2-6c1e-7b3a-9f10-2a4b5c6d7e8f}/dist/acme/tools/1.0_ref.zip'];

        yield 'organization id as a urn' => ['pri.vate/org/urn:uuid:018fd3a2-6c1e-7b3a-9f10-2a4b5c6d7e8f/dist/acme/tools/1.0_ref.zip'];

        yield 'checksum file' => [$base . '/acme/tools/1.0_ref.sha256'];

        yield 'backup copy' => [$base . '/acme/tools/1.0_ref.zip.bak'];

        yield 'invalid utf-8 in the version' => [$base . "/acme/tools/1.0\xff_ref.zip"];

        yield 'space in the reference' => [$base . '/acme/tools/1.0_re f.zip'];

        yield 'extra level' => [$base . '/acme/tools/extra/1.0_ref.zip'];

        yield 'missing level' => [$base . '/acme/1.0_ref.zip'];

        yield 'foreign prefix' => [str_replace('pri.vate', 'priXvate', $base) . '/acme/tools/1.0_ref.zip'];

        yield 'leading segment' => ['x/' . $base . '/acme/tools/1.0_ref.zip'];

        yield 'uppercase package' => [$base . '/Acme/tools/1.0_ref.zip'];

        yield 'metadata sidecar' => [$base . '/acme/tools/1.0_ref.zip.metadata.json'];

        yield 'no underscore' => [$base . '/acme/tools/1.0-ref.zip'];

        yield 'no extension' => [$base . '/acme/tools/1_ref'];

        yield 'trailing newline' => [$base . '/acme/tools/1.0_ref.zip' . "\n"];
    }

    public function testRejectsNonCanonicalPackageName(): void
    {
        $packageArchiveKeyGenerator = new PackageArchiveKeyGenerator('private');

        $this->expectException(InvalidArgumentException::class);

        $packageArchiveKeyGenerator->key('org-1', 'acme', '1.0.0', 'ref');
    }
}
