<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Domain\Entities\PipelineStage;
use Vendre\Crm\Domain\RepositoryInterfaces\AuditLogRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\PipelineStageRepositoryInterface;

/**
 * Business logic for pipeline stages (configurable per workspace).
 *
 * @param array<string, mixed> $raw
 */
class PipelineStageService
{
    public function __construct(
        private PipelineStageRepositoryInterface $stageRepo,
        private AuditLogRepositoryInterface $auditRepo,
    ) {}

    /**
     * @return list<PipelineStage>
     */
    public function listStages(string $workspaceId): array
    {
        return $this->stageRepo->findByWorkspace($workspaceId);
    }

    public function getStage(string $workspaceId, string $id): ?PipelineStage
    {
        $stage = $this->stageRepo->findInWorkspace($workspaceId, $id);
        if ($stage === null || $stage->workspaceId !== $workspaceId) {
            return null;
        }
        return $stage;
    }

    public function findBySlug(string $workspaceId, string $slug): ?PipelineStage
    {
        return $this->stageRepo->findBySlug($workspaceId, $slug);
    }

    public function createStage(string $workspaceId, array $raw, ?string $userId = null, ?string $ip = null): PipelineStage
    {
        if (trim($raw['name'] ?? '') === '') {
            throw new \InvalidArgumentException('Stage name is required.');
        }
        $slug = $raw['slug'] ?? $this->slugify($raw['name']);
        if ($this->stageRepo->findBySlug($workspaceId, $slug) !== null) {
            throw new \InvalidArgumentException('A stage with this slug already exists.');
        }

        $entity = new PipelineStage(
            null,
            $workspaceId,
            $raw['name'],
            $slug,
            (int) ($raw['sort_order'] ?? 0),
            $raw['color'] ?? null,
            (bool) ($raw['is_default'] ?? false),
            (bool) ($raw['is_closed_won'] ?? false),
            (bool) ($raw['is_closed_lost'] ?? false),
            new \DateTimeImmutable(),
        );

        $id = $this->stageRepo->save($entity);
        $entity = $this->stageRepo->findInWorkspace($workspaceId, $id);
        if ($entity === null) {
            throw new \RuntimeException('Failed to persist pipeline stage.');
        }

        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'create', 'pipeline_stage', $id, null, $this->entityToArray($entity), $ip);
        return $entity;
    }

    public function updateStage(string $workspaceId, string $id, array $raw, ?string $userId = null, ?string $ip = null): PipelineStage
    {
        $existing = $this->getStage($workspaceId, $id);
        if ($existing === null) {
            throw new \DomainException('Pipeline stage not found or not accessible.');
        }

        $old = $this->entityToArray($existing);
        $slug = $raw['slug'] ?? $existing->slug;
        if ($slug !== $existing->slug && $this->stageRepo->findBySlug($workspaceId, $slug) !== null) {
            throw new \InvalidArgumentException('A stage with this slug already exists.');
        }

        $entity = new PipelineStage(
            $id,
            $workspaceId,
            $raw['name'] ?? $existing->name,
            $slug,
            (int) ($raw['sort_order'] ?? $existing->sortOrder),
            $raw['color'] ?? $existing->color,
            (bool) ($raw['is_default'] ?? $existing->isDefault),
            (bool) ($raw['is_closed_won'] ?? $existing->isClosedWon),
            (bool) ($raw['is_closed_lost'] ?? $existing->isClosedLost),
            $existing->createdAt,
            new \DateTimeImmutable(),
        );

        $this->stageRepo->save($entity);
        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'update', 'pipeline_stage', $id, $old, $this->entityToArray($entity), $ip);
        return $entity;
    }

    public function deleteStage(string $workspaceId, string $id, ?string $userId = null, ?string $ip = null): bool
    {
        $existing = $this->getStage($workspaceId, $id);
        if ($existing === null) {
            return false;
        }
        // Prevent deleting the last stage or default stages is a business rule; here we allow but log.
        $result = $this->stageRepo->deleteInWorkspace($workspaceId, $id);
        if ($result) {
            $this->auditRepo->log($workspaceId, $userId ?? 'system', 'delete', 'pipeline_stage', $id, $this->entityToArray($existing), null, $ip);
        }
        return $result;
    }

    public function seedDefaultStages(string $workspaceId, ?string $userId = null, ?string $ip = null): array
    {
        $defaults = [
            ['name' => 'New', 'slug' => 'new', 'sort_order' => 1, 'color' => '#6B7280', 'is_default' => true],
            ['name' => 'Contacted', 'slug' => 'contacted', 'sort_order' => 2, 'color' => '#3B82F6'],
            ['name' => 'Qualified', 'slug' => 'qualified', 'sort_order' => 3, 'color' => '#10B981'],
            ['name' => 'Meeting Scheduled', 'slug' => 'meeting_scheduled', 'sort_order' => 4, 'color' => '#6366F1'],
            ['name' => 'Proposal Sent', 'slug' => 'proposal_sent', 'sort_order' => 5, 'color' => '#F59E0B'],
            ['name' => 'Negotiation', 'slug' => 'negotiation', 'sort_order' => 6, 'color' => '#EC4899'],
            ['name' => 'Won', 'slug' => 'won', 'sort_order' => 7, 'color' => '#10B981', 'is_closed_won' => true],
            ['name' => 'Lost', 'slug' => 'lost', 'sort_order' => 8, 'color' => '#EF4444', 'is_closed_lost' => true],
        ];

        $created = [];
        foreach ($defaults as $stage) {
            $created[] = $this->createStage($workspaceId, $stage, $userId, $ip);
        }
        return $created;
    }

    private function slugify(string $text): string
    {
        $slug = mb_strtolower(trim($text));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
        return trim($slug, '-');
    }

    /**
     * @return array<string, mixed>
     */
    private function entityToArray(PipelineStage $s): array
    {
        return [
            'id' => $s->id,
            'name' => $s->name,
            'slug' => $s->slug,
            'sort_order' => $s->sortOrder,
            'color' => $s->color,
            'is_default' => $s->isDefault,
            'is_closed_won' => $s->isClosedWon,
            'is_closed_lost' => $s->isClosedLost,
        ];
    }
}
