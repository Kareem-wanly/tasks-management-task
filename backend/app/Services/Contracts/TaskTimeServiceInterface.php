<?php

declare(strict_types=1);

namespace App\Services\Contracts;

use App\DTOs\Task\StopTimerDTO;
use App\DTOs\Task\TimeEntryDTO;
use App\DTOs\Task\TimeLogDTO;
use App\Models\Task;
use App\Models\TaskElapsedItem;
use App\Models\User;

interface TaskTimeServiceInterface
{
    /** The log, fresh from Bitrix; our last copy when Bitrix can't be reached. */
    public function open(User $viewer, Task $task): TimeLogDTO;

    public function add(User $actor, Task $task, TimeEntryDTO $time): TimeLogDTO;

    public function update(User $actor, TaskElapsedItem $entry, TimeEntryDTO $time): TimeLogDTO;

    public function delete(User $actor, TaskElapsedItem $entry): TimeLogDTO;

    /**
     * Starts the actor's timer here; a timer running on another task is stopped
     * and logged. As in Bitrix24: refused on a completed task, and a pending
     * task moves to "In progress".
     */
    public function startTimer(User $actor, Task $task): TimeLogDTO;

    /**
     * The task was completed: every timer on it stops and logs its time in
     * its owner's name, as Bitrix24's "Complete" does. A timer whose time
     * Bitrix refuses keeps running (logged as a warning), so no time is lost.
     */
    public function stopTimersOn(Task $task): void;

    /**
     * The task is gone: drops the timers still running on it, unlogged (a
     * deleted task takes no time). A timer whose time was lost is warned about.
     */
    public function dropTimersOn(Task $task): void;

    /** Stops the actor's timer on this task; a second stop (double click, other tab) changes nothing. */
    public function stopTimer(User $actor, Task $task, StopTimerDTO $stop): TimeLogDTO;
}
