<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Task;
use App\Services\Contracts\TaskTimeServiceInterface;

/**
 * Tasks are soft-deleted, so the database never cascades to their running
 * timers. Whoever deletes the task (us, Bitrix24, its project), its timers go
 * with it, or they would run on when the task is restored.
 */
final readonly class TaskTimerObserver
{
    public function __construct(private TaskTimeServiceInterface $time) {}

    public function deleted(Task $task): void
    {
        $this->time->dropTimersOn($task);
    }
}
