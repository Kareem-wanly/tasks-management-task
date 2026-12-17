<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\RunningTimer;
use App\Models\Task;
use App\Models\TaskElapsedItem;
use App\Models\User;
use App\Repositories\Contracts\TimeEntryRepositoryInterface;
use Illuminate\Support\Collection;

final class EloquentTimeEntryRepository implements TimeEntryRepositoryInterface
{
    /** @return Collection<int, TaskElapsedItem> */
    public function forTask(Task $task): Collection
    {
        return $task->elapsedItems()->with(['user', 'task'])->latest('created_date')->orderByDesc('id')->get();
    }

    public function create(Task $task, int $userId, int $seconds, ?string $comment): TaskElapsedItem
    {
        return $task->elapsedItems()->create(['user_id' => $userId, 'seconds' => $seconds, 'comment' => $comment, 'created_date' => now()]);
    }

    public function update(TaskElapsedItem $entry, array $attributes): void
    {
        $entry->update($attributes);
    }

    public function delete(TaskElapsedItem $entry): void
    {
        $entry->delete();
    }

    public function updateTaskTotal(Task $task): void
    {
        $total = (int) $task->elapsedItems()->sum('seconds');

        if ($task->time_spent !== $total) {
            Task::withoutTimestamps(fn () => $task->forceFill(['time_spent' => $total])->saveQuietly());
        }
    }

    public function runningTimer(User $user): ?RunningTimer
    {
        return RunningTimer::with('task')->where('user_id', $user->id)->first();
    }

    public function runningTimersOn(Task $task): Collection
    {
        return RunningTimer::with('user')->where('task_id', $task->id)->get();
    }

    public function deleteRunningTimersOn(Task $task): int
    {
        return RunningTimer::where('task_id', $task->id)->toBase()->delete();
    }

    public function startTimer(User $user, Task $task): RunningTimer
    {
        return RunningTimer::create(['user_id' => $user->id, 'task_id' => $task->id, 'started_at' => now()]);
    }

    public function deleteTimer(RunningTimer $timer): void
    {
        $timer->delete();
    }

    public function claimTimer(RunningTimer $timer): bool
    {
        return RunningTimer::whereKey($timer->getKey())->delete() === 1;
    }

    public function restoreTimer(RunningTimer $timer): void
    {
        RunningTimer::create(['user_id' => $timer->user_id, 'task_id' => $timer->task_id, 'started_at' => $timer->started_at]);
    }

    public function bitrixEntries(Task $task): Collection
    {
        return $task->elapsedItems()->whereNotNull('bitrix_item_id')->get()->keyBy('bitrix_item_id');
    }

    public function save(TaskElapsedItem $entry): void
    {
        $entry->save();
    }

    public function deleteBitrixEntriesExcept(Task $task, array $bitrixItemIds): void
    {
        $task->elapsedItems()->whereNotNull('bitrix_item_id')->whereNotIn('bitrix_item_id', $bitrixItemIds ?: [0])->delete();
    }
}
