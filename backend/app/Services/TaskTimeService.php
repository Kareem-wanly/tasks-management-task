<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\Bitrix\SyncBitrixTimeLogAction;
use App\DTOs\Task\StopTimerDTO;
use App\DTOs\Task\TimeEntryDTO;
use App\DTOs\Task\TimeLogDTO;
use App\Exceptions\Bitrix\BitrixException;
use App\Exceptions\Task\TimerOnFinishedTaskException;
use App\Exceptions\Task\TimerRunningOnAnotherTaskException;
use App\Exceptions\Task\TimerStartedElsewhereException;
use App\Integrations\Bitrix24\Contracts\BitrixTimeRepositoryInterface;
use App\Models\RunningTimer;
use App\Models\Task;
use App\Models\TaskElapsedItem;
use App\Models\User;
use App\Repositories\Contracts\TaskRepositoryInterface;
use App\Repositories\Contracts\TimeEntryRepositoryInterface;
use App\Services\Contracts\TaskServiceInterface;
use App\Services\Contracts\TaskTimeServiceInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Step 4.4: a task's time log and the employee's timer. Bitrix sends no
 * events for the time log, so it is fetched each time the task is opened.
 * Entries go to Bitrix first, in the employee's name; tasks of local-only
 * projects keep their log here only.
 *
 * The timer is ours (Bitrix has no REST method for its own): stopping it
 * logs the time. As in Bitrix, starting one stops the running one.
 */
final readonly class TaskTimeService implements TaskTimeServiceInterface
{
    public function __construct(
        private TimeEntryRepositoryInterface $entries,
        private TaskRepositoryInterface $tasks,
        private BitrixTimeRepositoryInterface $bitrixTime,
        private SyncBitrixTimeLogAction $timeSync,
        private TaskServiceInterface $taskService,
    ) {}

    /** The log, fresh from Bitrix; our last copy when Bitrix can't be reached. */
    public function open(User $viewer, Task $task): TimeLogDTO
    {
        $stale = false;

        if ($task->isInBitrix()) {
            try {
                $this->refreshFromBitrix($task);
            } catch (BitrixException $e) {
                Log::warning('Bitrix24 time log not refreshed; showing our copy.', ['task_id' => $task->id, 'error' => $e->getMessage()]);
                $stale = true;
            }
        }

        return $this->current($viewer, $task, $stale);
    }

    public function add(User $actor, Task $task, TimeEntryDTO $time): TimeLogDTO
    {
        $this->ensureTracking($task);
        $this->logTime($actor, $task, $time->seconds, $time->comment);

        return $this->current($actor, $task);
    }

    public function update(User $actor, TaskElapsedItem $entry, TimeEntryDTO $time): TimeLogDTO
    {
        $seconds = $time->seconds;
        $comment = $time->comment;
        $task = $entry->task;

        if ($task->isInBitrix()) {
            $this->ensureSignedInWithBitrix($actor);
            $this->bitrixTime->update($actor, $task->bitrix_task_id, (int) $entry->bitrix_item_id, $seconds, $comment);
            $this->refreshFromBitrix($task);
        } else {
            $this->entries->update($entry, ['seconds' => $seconds, 'comment' => $comment]);
            $this->entries->updateTaskTotal($task);
        }

        return $this->current($actor, $task);
    }

    public function delete(User $actor, TaskElapsedItem $entry): TimeLogDTO
    {
        $task = $entry->task;

        if ($task->isInBitrix()) {
            $this->ensureSignedInWithBitrix($actor);
            $this->bitrixTime->delete($actor, $task->bitrix_task_id, (int) $entry->bitrix_item_id);
            $this->refreshFromBitrix($task);
        } else {
            $this->entries->delete($entry);
            $this->entries->updateTaskTotal($task);
        }

        return $this->current($actor, $task);
    }

    /** Starts the actor's timer here; a timer running on another task is stopped and logged. */
    public function startTimer(User $actor, Task $task): TimeLogDTO
    {
        $this->ensureTracking($task);
        if ($task->completed_at !== null) {
            throw new TimerOnFinishedTaskException;
        }

        $running = $this->entries->runningTimer($actor);
        $stopped = null;

        if ($running?->task_id !== $task->id) {
            $stopped = $running instanceof RunningTimer ? $this->stopRunning($actor, $running, null) : null;

            try {
                $this->entries->startTimer($actor, $task);
            } catch (UniqueConstraintViolationException) {
                // Another request (a second click or tab) started a timer at the same moment.
                throw new TimerStartedElsewhereException;
            }
        }

        $this->startWork($actor, $task);

        return $this->current($actor, $task, stoppedTask: $stopped);
    }

    public function stopTimersOn(Task $task): void
    {
        foreach ($this->entries->runningTimersOn($task) as $timer) {
            // Timers go with their user (cascade), so an owner is always there; the check is for the types.
            if (! $timer->user instanceof User) {
                continue;
            }

            try {
                $this->stopRunning($timer->user, $timer, null);
            } catch (BitrixException $e) {
                Log::warning('Timer not stopped with its task: Bitrix24 refused the time.', [
                    'task_id' => $task->id, 'user_id' => $timer->user_id, 'error' => BitrixException::redactSecrets($e->getMessage()),
                ]);
            }
        }
    }

    public function dropTimersOn(Task $task): void
    {
        $dropped = $this->entries->deleteRunningTimersOn($task);

        if ($dropped > 0) {
            Log::warning('Running timers dropped with their deleted task; their time was not logged.', ['task_id' => $task->id, 'timers' => $dropped]);
        }
    }

    /** Stops the actor's timer on this task; a second stop (double click, other tab) changes nothing. */
    public function stopTimer(User $actor, Task $task, StopTimerDTO $stop): TimeLogDTO
    {
        $comment = $stop->comment;
        $timer = $this->entries->runningTimer($actor);

        if ($timer instanceof RunningTimer && $timer->task_id !== $task->id) {
            throw new TimerRunningOnAnotherTaskException;
        }

        if ($timer instanceof RunningTimer) {
            $this->stopRunning($actor, $timer, $comment);
            $this->tasks->reload($task);
        }

        return $this->current($actor, $task);
    }

    /**
     * Logs the timer's time and removes it. The timer row is claimed first, so
     * two requests stopping it at once can't log its time twice. When Bitrix
     * refuses, the timer is put back, so no time is lost and the employee can
     * try again.
     *
     * @return Task|null The task the time went to.
     */
    private function stopRunning(User $actor, RunningTimer $timer, ?string $comment): ?Task
    {
        $seconds = $timer->seconds();

        if (! $this->entries->claimTimer($timer)) {
            return null;
        }

        $task = $this->tasks->find($timer->task_id);

        // A task deleted meanwhile has nowhere to log to.
        if ($task instanceof Task && $seconds > 0) {
            try {
                $this->logTime($actor, $task, $seconds, $comment);
            } catch (Throwable $e) {
                $this->entries->restoreTimer($timer);

                throw $e;
            }
        }

        return $task;
    }

    private function logTime(User $actor, Task $task, int $seconds, ?string $comment): void
    {
        if ($task->isInBitrix()) {
            $this->ensureSignedInWithBitrix($actor);
            $this->bitrixTime->add($actor, $task->bitrix_task_id, $seconds, $comment);
            $this->refreshFromBitrix($task);

            return;
        }

        $this->entries->create($task, $actor->id, $seconds, $comment);
        $this->entries->updateTaskTotal($task);
    }

    /**
     * The timer runs whatever happens to the status: a refusal of "start" in
     * Bitrix (or an employee not signed in with Bitrix) is only logged.
     */
    private function startWork(User $actor, Task $task): void
    {
        try {
            $this->taskService->startWork($actor, $task);
        } catch (BitrixException $e) {
            Log::warning('Timer started, but the task stayed in its status: Bitrix24 refused to start it.', [
                'task_id' => $task->id, 'user_id' => $actor->id, 'error' => BitrixException::redactSecrets($e->getMessage()),
            ]);
        }
    }

    private function ensureTracking(Task $task): void
    {
        if (! $task->allow_time_tracking) {
            throw ValidationException::withMessages(['task' => 'Turn on time tracking for this task first.']);
        }
    }

    private function current(User $viewer, Task $task, bool $stale = false, ?Task $stoppedTask = null): TimeLogDTO
    {
        return new TimeLogDTO($task, $this->entries->forTask($task), $this->entries->runningTimer($viewer), $stale, $stoppedTask);
    }

    /** Brings our copy of the task's time log up to date. */
    private function refreshFromBitrix(Task $task): void
    {
        $this->timeSync->handle($task, $this->bitrixTime->list($task->bitrixId()));
    }

    /** Changes go to Bitrix with the employee's own token. */
    private function ensureSignedInWithBitrix(User $actor): void
    {
        if (! $actor->isLinkedToBitrix()) {
            throw BitrixException::missingToken();
        }
    }
}
