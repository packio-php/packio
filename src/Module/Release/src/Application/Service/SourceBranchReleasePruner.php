<?php

declare(strict_types=1);

namespace Packio\Release\Application\Service;

use Packio\Release\Domain\Entity\Release;
use Packio\Release\Domain\Repository\ReleaseRepositoryInterface;

use function array_filter;
use function array_values;
use function in_array;
use function is_array;
use function trim;

final readonly class SourceBranchReleasePruner
{
    public function __construct(
        private ReleaseRepositoryInterface $releaseRepository,
    ) {}

    /**
     * Deletes branch releases of the source whose version was not published in this sync.
     *
     * @param list<string> $publishedVersions versions published in this sync
     * @param list<string> $syncedBranches    branch names that took part in this sync
     * @param list<string> $skippedReferences reference names skipped in this sync
     *
     * @return list<array{version: string, reference: string, reason: string, storage_key: string}>
     */
    public function pruneForSourcePackage(
        string $organizationId,
        string $sourceId,
        string $packageName,
        array $publishedVersions,
        array $syncedBranches,
        array $skippedReferences,
    ): array {
        $resolvedSourceId = trim($sourceId);
        if ('' === $resolvedSourceId) {
            return [];
        }

        $releases = array_values(array_filter(
            $this->releaseRepository->findByPackageName($packageName, trim($organizationId)),
            static fn (Release $release): bool => ($release->sourceData()['source_id'] ?? null) === $resolvedSourceId,
        ));

        $pruned = [];
        foreach ($releases as $release) {
            $reference = (string) $release->upstreamReference();
            if ('branch' !== $release->referenceType()
                || '' === $reference
                || in_array($release->version(), $publishedVersions, true)
                || in_array($reference, $skippedReferences, true)
            ) {
                continue;
            }

            // Read the archive key before the release is gone.
            $storage = $release->distData()['storage'] ?? null;
            $key     = is_array($storage) ? (string) ($storage['key'] ?? '') : '';

            $this->releaseRepository->deleteAndFlush($release);

            $pruned[] = [
                'version'     => $release->version(),
                'reference'   => $reference,
                'reason'      => in_array($reference, $syncedBranches, true) ? 'version_changed' : 'reference_deleted',
                'storage_key' => $key,
            ];
        }

        return $pruned;
    }
}
