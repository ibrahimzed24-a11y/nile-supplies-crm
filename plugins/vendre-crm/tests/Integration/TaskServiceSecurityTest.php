<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

/**
 * TaskService security: owner and author come from the acting user, the
 * due date is strict, and update/complete stay inside the workspace.
 */
final class TaskServiceSecurityTest extends IntegrationTestCase
{
    public function test_create_ignores_posted_owner_author_and_workspace(): void
    {
        $task = $this->taskService()->createTask($this->workspaceId, [
            'title' => 'Call back',
            'owner_id' => 'user-intruder',
            'created_by' => 'user-intruder',
            'workspace_id' => $this->workspaceIdB,
        ], $this->userId);

        $this->assertSame($this->userId, $task->ownerId);
        $this->assertSame($this->userId, $task->createdBy);
        $this->assertSame($this->workspaceId, $task->workspaceId);
    }

    public function test_update_keeps_owner_and_saves(): void
    {
        $task = $this->taskService()->createTask($this->workspaceId, ['title' => 'Old'], $this->userId);
        $updated = $this->taskService()->updateTask($this->workspaceId, (string) $task->id, [
            'title' => 'New',
            'status' => 'in_progress',
            'owner_id' => 'user-intruder',
        ], $this->userId);

        $this->assertSame('New', $updated->title);
        $this->assertSame($this->userId, $updated->ownerId);
        $stored = $this->taskService()->getTask($this->workspaceId, (string) $task->id);
        $this->assertNotNull($stored);
        $this->assertSame('New', $stored->title);
        $this->assertSame('in_progress', $stored->status);
    }

    public function test_complete_sets_completed_at(): void
    {
        $task = $this->taskService()->createTask($this->workspaceId, ['title' => 'Send quote'], $this->userId);
        $done = $this->taskService()->completeTask($this->workspaceId, (string) $task->id, $this->userId);

        $this->assertNotNull($done);
        $this->assertSame('completed', $done->status);
        $this->assertNotNull($done->completedAt);
        $stored = $this->taskService()->getTask($this->workspaceId, (string) $task->id);
        $this->assertSame('completed', $stored?->status);
    }

    public function test_complete_refuses_task_of_another_workspace(): void
    {
        $foreign = $this->taskService()->createTask($this->workspaceIdB, ['title' => 'Agency task'], $this->userId);

        $this->assertNull($this->taskService()->completeTask($this->workspaceId, (string) $foreign->id, $this->userId));
        $this->assertSame('pending', $this->taskService()->getTask($this->workspaceIdB, (string) $foreign->id)?->status);
    }

    public function test_update_refuses_task_of_another_workspace(): void
    {
        $foreign = $this->taskService()->createTask($this->workspaceIdB, ['title' => 'Agency task'], $this->userId);

        $this->expectException(\DomainException::class);
        $this->taskService()->updateTask($this->workspaceId, (string) $foreign->id, ['title' => 'Hijack'], $this->userId);
    }

    public function test_invalid_due_dates_are_rejected(): void
    {
        foreach (['2026-02-30', 'tomorrow', '15/11/2026'] as $due) {
            try {
                $this->taskService()->createTask($this->workspaceId, ['title' => 'Due', 'due_date' => $due], $this->userId);
                $this->fail('Accepted due date ' . $due);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_valid_due_date_is_saved(): void
    {
        $task = $this->taskService()->createTask($this->workspaceId, ['title' => 'Due', 'due_date' => '2026-11-15'], $this->userId);

        $this->assertSame('2026-11-15', $task->dueDate?->format('Y-m-d'));
    }

    public function test_non_string_input_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->taskService()->createTask($this->workspaceId, ['title' => ['x']], $this->userId);
    }
}
