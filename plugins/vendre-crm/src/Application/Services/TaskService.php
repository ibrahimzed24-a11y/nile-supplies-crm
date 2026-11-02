<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Application\DTOs\TaskData;
use Vendre\Crm\Domain\Entities\Task;
use Vendre\Crm\Domain\RepositoryInterfaces\AuditLogRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\TaskRepositoryInterface;

class TaskService
{
    public function __construct(
        private TaskRepositoryInterface $taskRepo,
        private AuditLogRepositoryInterface $auditRepo,
    ) {}

    /**
     * @return list<Task>
     */
    public function listTasks(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array
    {
        return $this->taskRepo->findByWorkspace($workspaceId, $filters, $page, $perPage);
    }

    public function countTasks(string $workspaceId, array $filters = []): int
    {
        return $this->taskRepo->countByWorkspace($workspaceId, $filters);
    }

    public function findDueToday(string $workspaceId): array
    {
        return $this->taskRepo->findDueToday($workspaceId);
    }

    public function findOverdue(string $workspaceId): array
    {
        return $this->taskRepo->findOverdue($workspaceId);
    }

    public function findUpcoming(string $workspaceId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->taskRepo->findUpcoming($workspaceId, $from, $to);
    }

    public function findCompleted(string $workspaceId, int $page = 1, int $perPage = 25): array
    {
        return $this->taskRepo->findCompleted($workspaceId, $page, $perPage);
    }

    public function getTask(string $workspaceId, string $id): ?Task
    {
        $task = $this->taskRepo->findInWorkspace($workspaceId, $id);
        if ($task === null || $task->workspaceId !== $workspaceId) {
            return null;
        }
        return $task;
    }

    public function createTask(string $workspaceId, array $raw, ?string $userId = null, ?string $ip = null): Task
    {
        $data = $this->taskData($raw);

        $entity = new Task(
            null,
            $workspaceId,
            $data->title,
            $data->description,
            $data->dueDate,
            $data->priority,
            $data->status,
            $data->relatedType,
            $data->relatedId,
            $userId,
            null,
            $userId,
            new \DateTimeImmutable(),
        );

        $id = $this->taskRepo->save($entity);
        $entity = $this->taskRepo->findInWorkspace($workspaceId, $id);
        if ($entity === null) {
            throw new \RuntimeException('Failed to persist task.');
        }

        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'create', 'task', $id, null, $this->entityToArray($entity), $ip);
        return $entity;
    }

    public function updateTask(string $workspaceId, string $id, array $raw, ?string $userId = null, ?string $ip = null): Task
    {
        $existing = $this->getTask($workspaceId, $id);
        if ($existing === null) {
            throw new \DomainException('Task not found or not accessible.');
        }

        $old = $this->entityToArray($existing);
        $data = $this->taskData($raw);

        $completedAt = $existing->completedAt;
        if ($data->status === 'completed' && $existing->status !== 'completed') {
            $completedAt = new \DateTimeImmutable();
        } elseif ($data->status !== 'completed') {
            $completedAt = null;
        }

        $entity = new Task(
            $id,
            $workspaceId,
            $data->title,
            $data->description,
            $data->dueDate,
            $data->priority,
            $data->status,
            $data->relatedType,
            $data->relatedId,
            $existing->ownerId,
            $completedAt,
            $existing->createdBy,
            $existing->createdAt,
            new \DateTimeImmutable(),
        );

        $this->taskRepo->save($entity);
        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'update', 'task', $id, $old, $this->entityToArray($entity), $ip);
        return $entity;
    }

    public function completeTask(string $workspaceId, string $id, ?string $userId = null, ?string $ip = null): ?Task
    {
        $existing = $this->getTask($workspaceId, $id);
        if ($existing === null || $existing->status === 'completed') {
            return $existing;
        }
        $now = new \DateTimeImmutable();
        $entity = new Task(
            $id,
            $workspaceId,
            $existing->title,
            $existing->description,
            $existing->dueDate,
            $existing->priority,
            'completed',
            $existing->relatedType,
            $existing->relatedId,
            $existing->ownerId,
            $now,
            $existing->createdBy,
            $existing->createdAt,
            $now,
        );
        $this->taskRepo->save($entity);
        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'update', 'task', $id, $this->entityToArray($existing), $this->entityToArray($entity), $ip);
        return $entity;
    }

    public function deleteTask(string $workspaceId, string $id, ?string $userId = null, ?string $ip = null): bool
    {
        $existing = $this->getTask($workspaceId, $id);
        if ($existing === null) {
            return false;
        }
        $result = $this->taskRepo->deleteInWorkspace($workspaceId, $id);
        if ($result) {
            $this->auditRepo->log($workspaceId, $userId ?? 'system', 'delete', 'task', $id, $this->entityToArray($existing), null, $ip);
        }
        return $result;
    }

    /**
     * Owner, author and workspace come from the caller, never from the input.
     *
     * @param array<string, mixed> $raw
     */
    private function taskData(array $raw): TaskData
    {
        unset($raw['owner_id'], $raw['created_by'], $raw['updated_by'], $raw['workspace_id']);
        foreach (['title', 'description', 'due_date', 'priority', 'status', 'related_type', 'related_id'] as $key) {
            if (isset($raw[$key]) && !is_string($raw[$key])) {
                throw new \InvalidArgumentException('Invalid task input.');
            }
        }
        $due = (string) ($raw['due_date'] ?? '');
        if ($due !== '') {
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})( \d{2}:\d{2}(:\d{2})?)?$/', $due, $m) !== 1
                || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                throw new \InvalidArgumentException('Invalid due date.');
            }
        }
        $data = TaskData::fromArray($raw);
        $this->validateTask($data);
        return $data;
    }

    private function validateTask(TaskData $data): void
    {
        if (trim($data->title) === '') {
            throw new \InvalidArgumentException('Task title is required.');
        }
        $allowedStatus = ['pending', 'in_progress', 'completed', 'cancelled'];
        if (!in_array($data->status, $allowedStatus, true)) {
            throw new \InvalidArgumentException('Invalid task status.');
        }
        $allowedPriority = ['low', 'medium', 'high', 'urgent'];
        if (!in_array($data->priority, $allowedPriority, true)) {
            throw new \InvalidArgumentException('Invalid task priority.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function entityToArray(Task $t): array
    {
        return [
            'id' => $t->id,
            'title' => $t->title,
            'description' => $t->description,
            'due_date' => $t->dueDate?->format('Y-m-d'),
            'priority' => $t->priority,
            'status' => $t->status,
            'related_type' => $t->relatedType,
            'related_id' => $t->relatedId,
            'owner_id' => $t->ownerId,
            'completed_at' => $t->completedAt?->format('Y-m-d H:i:s'),
        ];
    }
}
