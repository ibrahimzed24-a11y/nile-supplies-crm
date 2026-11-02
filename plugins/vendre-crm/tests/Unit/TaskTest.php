<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vendre\Crm\Domain\Entities\Task;

class TaskTest extends TestCase
{
    public function testIsOverdueReturnsFalseWhenCompleted(): void
    {
        $task = new Task(
            '1', 'ws', 'Task', null,
            new \DateTimeImmutable('yesterday'),
            'high', 'completed', 'lead', 'abc', 'user',
            new \DateTimeImmutable(), 'user', new \DateTimeImmutable(), new \DateTimeImmutable()
        );
        $this->assertFalse($task->isOverdue());
    }

    public function testIsOverdueReturnsTrueWhenDueBeforeTodayAndNotCompleted(): void
    {
        $task = new Task(
            '1', 'ws', 'Task', null,
            new \DateTimeImmutable('yesterday'),
            'high', 'pending', 'lead', 'abc', 'user',
            null, 'user', new \DateTimeImmutable(), new \DateTimeImmutable()
        );
        $this->assertTrue($task->isOverdue());
    }

    public function testIsDueTodayMatchesToday(): void
    {
        $task = new Task(
            '1', 'ws', 'Task', null,
            new \DateTimeImmutable('today'),
            'medium', 'pending', 'lead', 'abc', 'user',
            null, 'user', new \DateTimeImmutable(), new \DateTimeImmutable()
        );
        $this->assertTrue($task->isDueToday());
    }
}
