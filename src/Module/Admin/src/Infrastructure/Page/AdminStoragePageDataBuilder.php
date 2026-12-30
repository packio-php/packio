<?php

declare(strict_types=1);

namespace Packio\Admin\Infrastructure\Page;

use Cake\Chronos\Chronos;
use Packio\Organization\Api\OrganizationApiFacadeInterface;
use Packio\Registry\Api\ArchiveStorageMaintenanceApiFacadeInterface;
use Packio\Shared\Domain\Pagination\PaginationCriteria;
use Psr\Http\Message\ServerRequestInterface;

use function array_map;

final readonly class AdminStoragePageDataBuilder
{
    public function __construct(
        private ArchiveStorageMaintenanceApiFacadeInterface $archiveStorageMaintenanceApiFacade,
        private OrganizationApiFacadeInterface $organizationApiFacade,
    ) {}

    /**
     * @return array{storage: array<string, mixed>}
     */
    public function build(ServerRequestInterface $request): array
    {
        $report = $this->archiveStorageMaintenanceApiFacade->report(
            PaginationCriteria::fromArray($request->getQueryParams())->page,
        );

        $names = [];
        if ([] !== $report->organizations->items) {
            foreach ($this->organizationApiFacade->allOrganizations() as $organization) {
                $names[$organization->id] = $organization->name;
            }
        }

        $pagination = $report->organizations->toArray();
        unset($pagination['items']);

        return [
            'storage' => [
                'status'             => $report->status->value,
                'run_id'             => $report->runId,
                'job_id'             => $report->jobId,
                'checked_at'         => $report->checkedAt?->format(Chronos::ATOM),
                'cleaned_at'         => $report->cleanedAt?->format(Chronos::ATOM),
                'found'              => [
                    'count' => $report->foundCount,
                    'bytes' => $report->foundBytes,
                ],
                'deleted'            => [
                    'count' => $report->deletedCount,
                    'bytes' => $report->deletedBytes,
                ],
                'unrecognized_count' => $report->unrecognizedCount,
                'kept_count'         => $report->keptCount,
                'failed_count'       => $report->failedCount,
                'remaining_count'    => $report->remainingCount,
                'organizations'      => array_map(
                    static fn (array $organization): array => [
                        ...$organization,
                        'name'    => $names[$organization['id']] ?? 'Deleted organization',
                        'deleted' => ! isset($names[$organization['id']]),
                    ],
                    $report->organizations->items,
                ),
                'pagination'         => $pagination,
            ],
        ];
    }
}
