<?php

declare(strict_types=1);

namespace Packio\Publication\Application\Service;

use function array_key_exists;
use function array_map;
use function implode;
use function is_string;
use function ltrim;
use function preg_match;
use function rtrim;
use function strtolower;

final readonly class ComposerVersionResolver
{
    /**
     * @param array<string, mixed> $composer
     */
    public function resolve(array $composer, string $reference, string $defaultBranch, string $referenceType): string
    {
        $composerVersion = $composer['version'] ?? null;
        if (is_string($composerVersion) && '' !== $composerVersion) {
            return $composerVersion;
        }

        $isTag = 'tag' === $referenceType;

        if ($isTag && preg_match('/^v?(\d+\.\d+\.\d+(?:[-+][A-Za-z0-9.-]+)?)$/', $reference, $matches)) {
            return $matches[1];
        }

        if ($isTag && preg_match('/^v?(\d+(?:\.\d+)?(?:[-+][A-Za-z0-9.-]+)?)$/', $reference, $matches)) {
            return $matches[1];
        }

        if (
            array_key_exists('extra', $composer)
            && isset($composer['extra']['branch-alias'])
            && is_string($composer['extra']['branch-alias'][$reference] ?? null)
        ) {
            return $composer['extra']['branch-alias'][$reference];
        }

        if (
            array_key_exists('extra', $composer)
            && isset($composer['extra']['branch-alias'])
            && is_string($composer['extra']['branch-alias']['dev-' . $reference] ?? null)
        ) {
            return $composer['extra']['branch-alias']['dev-' . $reference];
        }

        if ('branch' === $referenceType && preg_match(
            '/^v?(\d+)(\.(?:\d+|[xX*]))?(\.(?:\d+|[xX*]))?(\.(?:\d+|[xX*]))?$/',
            $reference,
            $matches,
        )) {
            // Composer normalizeBranch: pad to four segments, collapse the trailing ".x" run.
            $segments = [$matches[1]];
            foreach ([2, 3, 4] as $i) {
                $segments[] = isset($matches[$i]) && '' !== $matches[$i] ? strtolower(ltrim($matches[$i], '.')) : 'x';
            }
            $segments = array_map(static fn (string $s): string => '*' === $s ? 'x' : $s, $segments);

            return 'x' === $segments[3]
                ? rtrim(implode('.', $segments), 'x.') . '.x-dev'
                : implode('.', $segments) . '-dev';
        }

        // Tags such as "1.x" are not stable versions and keep the old ".x-dev" name.
        if ($isTag && preg_match('/^v?(\d+(?:\.\d+)*)\.x$/', $reference, $matches)) {
            return $matches[1] . '.x-dev';
        }

        if ($reference === $defaultBranch) {
            return 'dev-' . $defaultBranch;
        }

        return 'dev-' . ltrim($reference, '/');
    }
}
