<?php

declare(strict_types=1);

namespace Packio\Registry\Domain\Entity;

use Ramsey\Uuid\UuidInterface;
use Sirix\Cycle\Extension\Domain\Contract\EntityInterface;

/**
 * Maps the storage_orphans table. The list can be long, so the repository reads and writes plain rows.
 */
class StorageOrphan implements EntityInterface
{
    public function __construct(
        private readonly string $storageKey = '',
        private readonly string $runId = '',
        private readonly string $organizationId = '',
        private readonly string $packageName = '',
        private readonly int $size = 0,
    ) {}

    public function storageKey(): string
    {
        return $this->storageKey;
    }

    public function runId(): string
    {
        return $this->runId;
    }

    public function organizationId(): string
    {
        return $this->organizationId;
    }

    public function packageName(): string
    {
        return $this->packageName;
    }

    public function size(): int
    {
        return $this->size;
    }

    public function getIdentifier(): null
    {
        return null;
    }

    public function setIdentifier(int|UuidInterface $identifier): void {}
}
