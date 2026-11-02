<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Application\DTOs\ActivityData;
use Vendre\Crm\Domain\Entities\Activity;
use Vendre\Crm\Domain\RepositoryInterfaces\ActivityRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\AuditLogRepositoryInterface;

class ActivityService
{
    public function __construct(
        private ActivityRepositoryInterface $activityRepo,
        private AuditLogRepositoryInterface $auditRepo,
    ) {}

    /**
     * @return list<Activity>
     */
    public function listActivities(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array
    {
        return $this->activityRepo->findByWorkspace($workspaceId, $filters, $page, $perPage);
    }

    public function countActivities(string $workspaceId, array $filters = []): int
    {
        return $this->activityRepo->countByWorkspace($workspaceId, $filters);
    }

    public function findActivitiesByRelated(string $workspaceId, string $relatedType, string $relatedId, int $page = 1, int $perPage = 25): array
    {
        return $this->activityRepo->findByRelated($workspaceId, $relatedType, $relatedId, $page, $perPage);
    }

    public function createActivity(string $workspaceId, array $raw, ?string $userId = null, ?string $ip = null): Activity
    {
        // Owner, author and workspace come from the caller, never from the input.
        unset($raw['owner_id'], $raw['created_by'], $raw['workspace_id']);
        foreach (['activity_type', 'related_type', 'related_id', 'date_time', 'outcome', 'notes'] as $key) {
            if (isset($raw[$key]) && !is_string($raw[$key])) {
                throw new \InvalidArgumentException('Invalid activity input.');
            }
        }
        try {
            $data = ActivityData::fromArray($raw);
        } catch (\Exception) {
            throw new \InvalidArgumentException('Invalid date and time.');
        }
        $this->validateActivity($data);

        $entity = new Activity(
            null,
            $workspaceId,
            $data->activityType,
            $data->relatedType,
            $data->relatedId,
            $data->dateTime,
            $data->outcome,
            $data->notes,
            $userId,
            $userId,
            new \DateTimeImmutable(),
        );

        $id = $this->activityRepo->save($entity);
        $entity = $this->activityRepo->findInWorkspace($workspaceId, $id);
        if ($entity === null) {
            throw new \RuntimeException('Failed to persist activity.');
        }

        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'create', 'activity', $id, null, $this->entityToArray($entity), $ip);
        return $entity;
    }

    public function deleteActivity(string $workspaceId, string $id, ?string $userId = null, ?string $ip = null): bool
    {
        $activity = $this->activityRepo->findInWorkspace($workspaceId, $id);
        if ($activity === null || $activity->workspaceId !== $workspaceId) {
            return false;
        }
        $result = $this->activityRepo->deleteInWorkspace($workspaceId, $id);
        if ($result) {
            $this->auditRepo->log($workspaceId, $userId ?? 'system', 'delete', 'activity', $id, $this->entityToArray($activity), null, $ip);
        }
        return $result;
    }

    private function validateActivity(ActivityData $data): void
    {
        $allowed = ['call', 'meeting', 'followup', 'email', 'note', 'other'];
        if (!in_array($data->activityType, $allowed, true)) {
            throw new \InvalidArgumentException('Invalid activity type.');
        }
        if (!in_array($data->relatedType, ['organization', 'contact', 'lead', 'deal'], true)) {
            throw new \InvalidArgumentException('Invalid related record type.');
        }
        if ($data->relatedType === '' || $data->relatedId === '') {
            throw new \InvalidArgumentException('Related record is required.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function entityToArray(Activity $a): array
    {
        return [
            'id' => $a->id,
            'activity_type' => $a->activityType,
            'related_type' => $a->relatedType,
            'related_id' => $a->relatedId,
            'date_time' => $a->dateTime->format('Y-m-d H:i:s'),
            'outcome' => $a->outcome,
            'notes' => $a->notes,
            'owner_id' => $a->ownerId,
        ];
    }
}
