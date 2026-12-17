<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Task;
use Illuminate\Queue\SerializesModels;

/**
 * We are about to delete a task (our "Delete"). The timers on it stop first
 * and log their time while the task still takes it, so a task restored from
 * the Bitrix24 recycle bin comes back with that time.
 */
final readonly class TaskDeleting
{
    use SerializesModels;

    public function __construct(
        public Task $task,
    ) {}
}
