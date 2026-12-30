<?php

declare(strict_types=1);

namespace Packio\Registry\Domain\Entity;

use Cake\Chronos\Chronos;
use Ramsey\Uuid\UuidInterface;
use Sirix\Cycle\Extension\Domain\Contract\EntityInterface;

/**
 * State of the latest archive storage check and of the cleanup that uses its result.
 */
class StorageMaintenance implements EntityInterface
{
    public const string SCOPE_ARCHIVES = 'archives';

    public const string STATUS_CHECKING = 'checking';
    public const string STATUS_READY    = 'ready';
    public const string STATUS_CLEANING = 'cleaning';
    public const string STATUS_CLEANED  = 'cleaned';
    public const string STATUS_FAILED   = 'failed';

    public function __construct(
        private readonly string $runId = '',
        private readonly string $status = self::STATUS_CHECKING,
        private readonly ?string $jobId = null,
        private readonly ?Chronos $checkedAt = null,
        private readonly ?Chronos $cleanedAt = null,
        private readonly int $foundCount = 0,
        private readonly int $foundBytes = 0,
        private readonly int $unrecognizedCount = 0,
        private readonly int $deletedCount = 0,
        private readonly int $deletedBytes = 0,
        private readonly int $keptCount = 0,
        private readonly int $failedCount = 0,
        private readonly string $scope = self::SCOPE_ARCHIVES,
    ) {}

    public function runId(): string
    {
        return $this->runId;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function jobId(): ?string
    {
        return $this->jobId;
    }

    public function checkedAt(): ?Chronos
    {
        return $this->checkedAt;
    }

    public function cleanedAt(): ?Chronos
    {
        return $this->cleanedAt;
    }

    public function foundCount(): int
    {
        return $this->foundCount;
    }

    public function foundBytes(): int
    {
        return $this->foundBytes;
    }

    public function unrecognizedCount(): int
    {
        return $this->unrecognizedCount;
    }

    public function deletedCount(): int
    {
        return $this->deletedCount;
    }

    public function deletedBytes(): int
    {
        return $this->deletedBytes;
    }

    public function keptCount(): int
    {
        return $this->keptCount;
    }

    public function failedCount(): int
    {
        return $this->failedCount;
    }

    public function scope(): string
    {
        return $this->scope;
    }

    public function getIdentifier(): null
    {
        return null;
    }

    public function setIdentifier(int|UuidInterface $identifier): void {}
}
