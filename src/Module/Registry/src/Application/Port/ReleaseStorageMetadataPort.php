<?php

declare(strict_types=1);

namespace Packio\Registry\Application\Port;

use Packio\Registry\Application\Dto\ReleaseData;

interface ReleaseStorageMetadataPort
{
    /**
     * @return null|array<string, mixed>
     */
    public function findDistStorageMetadata(string $organizationId, string $packageName, string $version): ?array;

    /**
     * @return list<string>
     */
    public function distStorageKeysForPackage(string $organizationId, string $packageName): array;

    /**
     * Every version of the packages, hidden ones included; package_name is returned as stored.
     *
     * @param list<string> $packageNames
     *
     * @return list<array{package_name: string, version: string, reference: string, storage_key: null|string}>
     */
    public function archiveReferencesForPackages(string $organizationId, array $packageNames): array;

    /**
     * @param array<string, mixed> $storageData
     */
    public function updateDistStorageMetadata(
        string $organizationId,
        string $packageName,
        string $version,
        array $storageData
    ): ?ReleaseData;
}
