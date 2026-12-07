<?php

declare(strict_types=1);

namespace PackioTest\Unit\Publication\Application\Service;

use Packio\Publication\Application\Service\ComposerVersionResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ComposerVersionResolver::class)]
final class ComposerVersionResolverTest extends TestCase
{
    /**
     * @param array<string, mixed> $composer
     */
    #[DataProvider('versionCases')]
    public function testResolve(
        array $composer,
        string $reference,
        string $defaultBranch,
        string $expected,
        string $type = 'tag'
    ): void {
        self::assertSame($expected, new ComposerVersionResolver()->resolve($composer, $reference, $defaultBranch, $type));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string, 2: string, 3: string, 4?: string}>
     */
    public static function versionCases(): iterable
    {
        yield 'composer version wins' => [[
            'version'        => '2.0.0',
        ], 'v1.0.0', 'main', '2.0.0'];

        yield 'semantic tag' => [[], 'v1.2.3', 'main', '1.2.3'];

        yield 'short semantic tag' => [[], 'v2.1', 'main', '2.1'];

        yield 'short numeric tag' => [[], '2.0', 'main', '2.0'];

        yield 'major numeric tag' => [[], '2', 'main', '2'];

        yield 'default branch' => [[], 'main', 'main', 'dev-main', 'branch'];

        yield 'tag x' => [[], '1.x', 'main', '1.x-dev'];

        yield 'tag non numeric' => [[], 'release-1', 'main', 'dev-release-1'];

        yield 'branch minor' => [[], '2015.8', 'main', '2015.8.x-dev', 'branch'];

        yield 'branch major' => [[], '2015', 'main', '2015.x-dev', 'branch'];

        yield 'branch v minor' => [[], 'v1.2', 'main', '1.2.x-dev', 'branch'];

        yield 'branch minor x' => [[], '2015.8.x', 'main', '2015.8.x-dev', 'branch'];

        yield 'branch minor upper X' => [[], '2015.8.X', 'main', '2015.8.x-dev', 'branch'];

        yield 'branch wildcard' => [[], '2015.*', 'main', '2015.x-dev', 'branch'];

        yield 'branch three segments' => [[], '1.2.3', 'main', '1.2.3.x-dev', 'branch'];

        yield 'branch four segments' => [[], '1.2.3.4', 'main', '1.2.3.4-dev', 'branch'];

        yield 'tag keeps stable minor' => [[], '2015.8', 'main', '2015.8'];

        yield 'tag v keeps stable minor' => [[], 'v2015.8', 'main', '2015.8'];

        yield 'tag prerelease' => [[], 'v1.0.0-beta1', 'main', '1.0.0-beta1'];

        yield 'branch alias' => [
            [
                'extra'          => [
                    'branch-alias' => [
                        'develop'      => '2.0.x-dev',
                    ],
                ],
            ],
            'develop',
            'main',
            '2.0.x-dev',
            'branch',
        ];

        yield 'composer style branch alias' => [
            [
                'extra' => [
                    'branch-alias' => [
                        'dev-2.x' => '2.0.x-dev',
                    ],
                ],
            ],
            '2.x',
            'main',
            '2.0.x-dev',
            'branch',
        ];

        yield 'numeric x branch' => [[], '2.x', 'main', '2.x-dev', 'branch'];

        yield 'numeric minor x branch' => [[], '2.0.x', 'main', '2.0.x-dev', 'branch'];

        yield 'fallback dev reference' => [[], 'feature/test', 'main', 'dev-feature/test', 'branch'];
    }
}
