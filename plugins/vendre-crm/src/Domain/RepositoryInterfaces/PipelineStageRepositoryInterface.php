<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\RepositoryInterfaces;

use Vendre\Crm\Domain\Entities\PipelineStage;

/**
 * @template-implements \Vendre\Crm\Domain\RepositoryInterfaces\CrudRepositoryInterface<PipelineStage>
 */
interface PipelineStageRepositoryInterface extends CrudRepositoryInterface
{
    public function findByWorkspace(string $workspaceId): array;

    public function findDefaultStages(string $workspaceId): array;

    public function findBySlug(string $workspaceId, string $slug): ?PipelineStage;
}
