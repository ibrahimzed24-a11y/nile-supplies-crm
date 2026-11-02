<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\RepositoryInterfaces;

use Vendre\Crm\Domain\Entities\Note;

/**
 * @template-implements \Vendre\Crm\Domain\RepositoryInterfaces\CrudRepositoryInterface<Note>
 */
interface NoteRepositoryInterface extends CrudRepositoryInterface
{
    public function findByWorkspace(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array;

    public function findByRelated(string $workspaceId, string $relatedType, string $relatedId): array;
}
