<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Domain\RepositoryInterfaces\ContactRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\DealRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\LeadRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\OrganizationRepositoryInterface;

/**
 * Global CRM search across organizations, contacts, leads, and deals.
 * Strictly scoped to a single workspace.
 *
 * @return array<string, list<mixed>>
 */
class GlobalSearchService
{
    public function __construct(
        private OrganizationRepositoryInterface $orgRepo,
        private ContactRepositoryInterface $contactRepo,
        private LeadRepositoryInterface $leadRepo,
        private DealRepositoryInterface $dealRepo,
    ) {}

    public function search(string $workspaceId, string $term, int $page = 1, int $perPage = 25): array
    {
        $limit = max(1, min($perPage, 100));

        return [
            'organizations' => $this->orgRepo->search($workspaceId, $term, $page, $limit),
            'contacts' => $this->contactRepo->search($workspaceId, $term, $page, $limit),
            'leads' => $this->leadRepo->search($workspaceId, $term, $page, $limit),
            'deals' => $this->dealRepo->findByWorkspace($workspaceId, [], $page, $limit),
        ];
    }
}
