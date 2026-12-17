<?php

declare(strict_types=1);

namespace App\Listeners\Task;

use App\Events\TaskFinished;
use App\Services\Contracts\TaskTimeServiceInterface;

/**
 * Runs in the request, not on the queue: the time is counted up to the
 * moment the task was completed, and the employee sees it logged at once
 * (Bitrix writes run in the request, see CLAUDE.md, accepted deviation QUE-6).
 */
final readonly class StopTaskTimersListener
{
    public function __construct(
        private TaskTimeServiceInterface $time,
    ) {}

    public function handle(TaskFinished $event): void
    {
        $this->time->stopTimersOn($event->task);
    }
}
