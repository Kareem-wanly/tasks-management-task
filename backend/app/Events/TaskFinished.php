<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Task;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Queue\SerializesModels;

/**
 * A task reached a closing status here (our "Complete"). As in Bitrix24,
 * whatever timers run on it stop and log their time.
 */
final readonly class TaskFinished implements ShouldDispatchAfterCommit
{
    use SerializesModels;

    public function __construct(
        public Task $task,
    ) {}
}
