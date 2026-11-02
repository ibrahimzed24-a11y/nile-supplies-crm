<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Domain\Entities\PipelineStage;
use Vendre\Crm\Domain\RepositoryInterfaces\AuditLogRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\PipelineStageRepositoryInterface;

/**
 * Business logic for pipeline stages (configurable per workspace).
 *
 * Every lookup is scoped to the workspace: a stage id of another workspace is "not found".
 * Deleting a stage that still holds deals throws DeletionBlockedException (from the repository).
 */
class PipelineStageService
{
    public const NAME_MAX = 100;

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

    /** @param array<string, mixed> $raw */
    public function createStage(string $workspaceId, array $raw, ?string $userId = null, ?string $ip = null): PipelineStage
    {
        $data = $this->validated($raw, null);
        $slug = is_string($raw['slug'] ?? null) && $raw['slug'] !== '' ? $raw['slug'] : $this->slugify($data['name']);
        if ($slug === '') {
            // Names without latin letters or digits (Arabic, for example) still need a slug.
            $slug = 'stage-' . substr(md5($data['name']), 0, 8);
        }
        if ($this->stageRepo->findBySlug($workspaceId, $slug) !== null) {
            throw new \InvalidArgumentException('A stage with this slug already exists.');
        }

        $entity = new PipelineStage(
            null,
            $workspaceId,
            $data['name'],
            $slug,
            is_numeric($raw['sort_order'] ?? null) ? (int) $raw['sort_order'] : $this->nextSortOrder($workspaceId),
            $data['color'],
            self::flag($raw['is_default'] ?? false),
            $data['won'],
            $data['lost'],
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

    /** @param array<string, mixed> $raw */
    public function updateStage(string $workspaceId, string $id, array $raw, ?string $userId = null, ?string $ip = null): PipelineStage
    {
        $existing = $this->getStage($workspaceId, $id);
        if ($existing === null) {
            throw new \DomainException('Pipeline stage not found or not accessible.');
        }

        $data = $this->validated($raw, $existing);
        $old = $this->entityToArray($existing);
        $slug = is_string($raw['slug'] ?? null) && $raw['slug'] !== '' ? $raw['slug'] : $existing->slug;
        if ($slug !== $existing->slug && $this->stageRepo->findBySlug($workspaceId, $slug) !== null) {
            throw new \InvalidArgumentException('A stage with this slug already exists.');
        }

        $entity = new PipelineStage(
            $id,
            $workspaceId,
            $data['name'],
            $slug,
            is_numeric($raw['sort_order'] ?? null) ? (int) $raw['sort_order'] : $existing->sortOrder,
            $data['color'],
            array_key_exists('is_default', $raw) ? self::flag($raw['is_default']) : $existing->isDefault,
            $data['won'],
            $data['lost'],
            $existing->createdAt,
            new \DateTimeImmutable(),
        );

        $this->stageRepo->save($entity);
        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'update', 'pipeline_stage', $id, $old, $this->entityToArray($entity), $ip);
        return $entity;
    }

    /**
     * Moves a stage one place up or down inside its own workspace. The whole list is renumbered
     * 1..n with the two neighbours swapped, so equal sort_order values cannot block the move.
     * Returns false when the stage is already first (up) or last (down).
     */
    public function reorderStage(string $workspaceId, string $id, string $direction, ?string $userId = null, ?string $ip = null): bool
    {
        if ($direction !== 'up' && $direction !== 'down') {
            throw new \InvalidArgumentException('Direction must be up or down.');
        }
        $stages = array_values(array_filter(
            $this->stageRepo->findByWorkspace($workspaceId, [], 1, 500),
            static fn (mixed $s): bool => $s instanceof PipelineStage && $s->workspaceId === $workspaceId,
        ));
        $index = null;
        foreach ($stages as $i => $stage) {
            if ($stage->id === $id) {
                $index = $i;
            }
        }
        if ($index === null) {
            throw new \DomainException('Pipeline stage not found or not accessible.');
        }
        $target = $direction === 'up' ? $index - 1 : $index + 1;
        if (!isset($stages[$target])) {
            return false;
        }

        $old = array_map(static fn (PipelineStage $s): string => (string) $s->id, $stages);
        [$stages[$index], $stages[$target]] = [$stages[$target], $stages[$index]];
        foreach ($stages as $pos => $stage) {
            $order = $pos + 1;
            if ($stage->sortOrder === $order) {
                continue;
            }
            $this->stageRepo->save(new PipelineStage(
                $stage->id,
                $workspaceId,
                $stage->name,
                $stage->slug,
                $order,
                $stage->color,
                $stage->isDefault,
                $stage->isClosedWon,
                $stage->isClosedLost,
                $stage->createdAt,
                new \DateTimeImmutable(),
            ));
        }
        $new = array_map(static fn (PipelineStage $s): string => (string) $s->id, $stages);
        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'update', 'pipeline_stage', $id, ['order' => $old], ['order' => $new], $ip);
        return true;
    }

    /**
     * @throws \Vendre\Crm\Infrastructure\Persistence\DeletionBlockedException when deals still use the stage
     */
    public function deleteStage(string $workspaceId, string $id, ?string $userId = null, ?string $ip = null): bool
    {
        $existing = $this->getStage($workspaceId, $id);
        if ($existing === null) {
            return false;
        }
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

    /**
     * Name 1..100 characters, colour #RRGGBB or empty, never closed-won and closed-lost at once.
     * Keys missing from $raw keep the value of $existing.
     *
     * @param array<string, mixed> $raw
     * @return array{name: string, color: ?string, won: bool, lost: bool}
     */
    private function validated(array $raw, ?PipelineStage $existing): array
    {
        $name = array_key_exists('name', $raw) ? (is_string($raw['name']) ? trim($raw['name']) : '') : ($existing?->name ?? '');
        if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
            throw new \InvalidArgumentException('Stage name is required and must be at most 100 characters.');
        }
        $color = array_key_exists('color', $raw) ? $raw['color'] : $existing?->color;
        if ($color === '') {
            $color = null;
        }
        if ($color !== null && (!is_string($color) || preg_match('/^#[0-9A-Fa-f]{6}$/', $color) !== 1)) {
            throw new \InvalidArgumentException('Stage colour must look like #RRGGBB.');
        }
        $won = array_key_exists('is_closed_won', $raw) ? self::flag($raw['is_closed_won']) : ($existing?->isClosedWon ?? false);
        $lost = array_key_exists('is_closed_lost', $raw) ? self::flag($raw['is_closed_lost']) : ($existing?->isClosedLost ?? false);
        if ($won && $lost) {
            throw new \InvalidArgumentException('A stage cannot be closed-won and closed-lost at the same time.');
        }
        return ['name' => $name, 'color' => $color, 'won' => $won, 'lost' => $lost];
    }

    private static function flag(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'on' || $value === 'yes';
    }

    private function nextSortOrder(string $workspaceId): int
    {
        $max = 0;
        foreach ($this->stageRepo->findByWorkspace($workspaceId, [], 1, 500) as $stage) {
            if ($stage instanceof PipelineStage && $stage->sortOrder > $max) {
                $max = $stage->sortOrder;
            }
        }
        return $max + 1;
    }

    private function slugify(string $text): string
    {
        $slug = mb_strtolower(trim($text));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
        return trim((string) $slug, '-');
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
