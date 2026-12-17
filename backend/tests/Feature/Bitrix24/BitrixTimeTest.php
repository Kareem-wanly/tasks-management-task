<?php

declare(strict_types=1);

namespace Tests\Feature\Bitrix24;

use App\Integrations\Bitrix24\BitrixToken;
use App\Jobs\Bitrix\ImportBitrixTimeJob;
use App\Jobs\Bitrix\SyncBitrixTaskJob;
use App\Models\Permission;
use App\Models\Project;
use App\Models\Role;
use App\Models\RunningTimer;
use App\Models\Task;
use App\Models\TaskElapsedItem;
use App\Models\User;
use App\Repositories\Contracts\ProjectRepositoryInterface;
use App\Repositories\Contracts\TimeEntryRepositoryInterface;
use App\Services\Contracts\TaskServiceInterface;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Step 4.4: time log and timer.
 */
class BitrixTimeTest extends TestCase
{
    use RefreshDatabase;

    /** Access token => Bitrix user ID. */
    private const TOKENS = ['actor-access' => 5, 'assignee-access' => 7, 'auditor-access' => 8];

    private User $actor;

    private Project $project;

    private Task $task;

    /** @var array<int, array<string, mixed>> The fake Bitrix time log of every task, by entry ID. */
    private array $log = [];

    private int $nextId = 1;

    /** null, 'unreachable' or 'refuse'. */
    private ?string $failure = null;

    /** A single Bitrix method that answers "access denied" (e.g. 'tasks.task.start'). */
    private ?string $refusedMethod = null;

    /** Bitrix status of task 15 as tasks.task.get returns it. */
    private string $bitrixStatus = '3';

    protected function setUp(): void
    {
        parent::setUp();
        config(['bitrix.portal' => 'portal.test']);
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->actor = $this->user(5, 'actor', Role::where('name', 'Administrator')->first());
        $this->useBitrixServiceAccount($this->actor);

        $this->project = Project::forceCreate(['title' => 'P', 'status' => 'active', 'owner_id' => $this->actor->id, 'bitrix_group_id' => 3]);
        $this->task = $this->task(15);

        Http::fake(function (Request $request) {
            if ($this->failure === 'unreachable') {
                throw new ConnectionException('timed out');
            }
            $method = basename(parse_url($request->url(), PHP_URL_PATH), '.json');
            if ($this->failure === 'refuse' || $this->refusedMethod === $method) {
                return Http::response(['error' => 'ACCESS_DENIED', 'error_description' => 'Access denied'], 403);
            }

            return Http::response(['result' => $this->bitrix($method, $request->data())]);
        });
        Sanctum::actingAs($this->actor);
    }

    public function test_opening_the_task_brings_in_the_bitrix_time_log(): void
    {
        $this->entry(15, 5, 600, 'Research');
        $this->entry(15, 99, 60);

        $this->getJson("/api/v1/tasks/{$this->task->id}/time")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.user.id', $this->actor->id)
            ->assertJsonPath('data.1.comment', 'Research')
            // Its CREATED_DATE, not the shifted DATE_START.
            ->assertJsonPath('data.1.created_date', '2026-11-16T11:23:52.000000Z')
            ->assertJsonPath('meta.time_spent', 660)
            ->assertJsonPath('meta.can_log', true);
    }

    public function test_bitrix_unreachable_shows_our_last_copy(): void
    {
        $this->entry(15, 5, 600);
        $this->getJson("/api/v1/tasks/{$this->task->id}/time");
        $this->failure = 'unreachable';

        $this->getJson("/api/v1/tasks/{$this->task->id}/time")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.stale', true);
    }

    public function test_time_is_logged_edited_and_deleted_as_the_employee(): void
    {
        $this->postJson("/api/v1/tasks/{$this->task->id}/time", ['hours' => 1, 'minutes' => 30, 'comment' => 'Design'])
            ->assertOk()
            ->assertJsonPath('meta.time_spent', 5400);
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), 'task.elapseditem.add.json')
            && $r['auth'] === 'actor-access' && $r['ARFIELDS'] === ['SECONDS' => 5400, 'COMMENT_TEXT' => 'Design']);

        $entry = TaskElapsedItem::sole();
        $this->putJson("/api/v1/time-entries/{$entry->id}", ['hours' => 0, 'minutes' => 45, 'comment' => null])->assertJsonPath('meta.time_spent', 2700);
        $this->deleteJson("/api/v1/time-entries/{$entry->id}")->assertJsonCount(0, 'data')->assertJsonPath('meta.time_spent', 0);
    }

    public function test_tracking_must_be_on_and_can_be_turned_on(): void
    {
        $this->task->forceFill(['allow_time_tracking' => false])->save();

        $this->postJson("/api/v1/tasks/{$this->task->id}/time", ['hours' => 1, 'minutes' => 0])->assertJsonValidationErrors('task');
        $this->postJson("/api/v1/tasks/{$this->task->id}/timer")->assertJsonValidationErrors('task');

        $this->putJson("/api/v1/tasks/{$this->task->id}", ['allow_time_tracking' => true, 'time_estimate' => 7200])->assertOk();
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), 'tasks.task.update.json')
            && $r['fields'] === ['ALLOW_TIME_TRACKING' => 'Y', 'TIME_ESTIMATE' => 7200]);
    }

    public function test_tasks_made_here_track_time(): void
    {
        $this->postJson("/api/v1/projects/{$this->project->id}/tasks", ['title' => 'New'])->assertCreated()->assertJsonPath('data.allow_time_tracking', true);

        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), 'tasks.task.add.json') && $r['fields']['ALLOW_TIME_TRACKING'] === 'Y');
    }

    public function test_stopping_the_timer_logs_the_time_in_bitrix(): void
    {
        $this->postJson("/api/v1/tasks/{$this->task->id}/timer")->assertOk()->assertJsonPath('meta.timer.task_id', $this->task->id);
        $this->travel(25)->minutes();

        $this->postJson("/api/v1/tasks/{$this->task->id}/timer/stop", ['comment' => 'Focus'])
            ->assertOk()
            ->assertJsonPath('meta.timer', null)
            ->assertJsonPath('meta.time_spent', 1500);
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), 'task.elapseditem.add.json') && $r['ARFIELDS'] === ['SECONDS' => 1500, 'COMMENT_TEXT' => 'Focus']);
    }

    /** Review B2: a double click (or a second tab) on Stop logs the time once. */
    public function test_a_second_stop_logs_nothing_more(): void
    {
        $this->postJson("/api/v1/tasks/{$this->task->id}/timer");
        $this->travel(25)->minutes();

        $this->postJson("/api/v1/tasks/{$this->task->id}/timer/stop")->assertOk();
        $this->postJson("/api/v1/tasks/{$this->task->id}/timer/stop")->assertOk()->assertJsonPath('meta.timer', null);

        $this->assertCount(1, Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), 'task.elapseditem.add.json')));
    }

    /** Review B2: of two requests stopping the same timer at once, only one gets to log it. */
    public function test_a_timer_can_be_claimed_only_once(): void
    {
        $this->postJson("/api/v1/tasks/{$this->task->id}/timer");
        $timer = RunningTimer::sole();
        $entries = resolve(TimeEntryRepositoryInterface::class);

        $this->assertTrue($entries->claimTimer($timer));
        $this->assertFalse($entries->claimTimer($timer));
    }

    /** Review B2: two requests starting a timer at once answer 409, not 500. */
    public function test_starting_twice_at_once_is_a_conflict_not_a_server_error(): void
    {
        RunningTimer::create(['user_id' => $this->actor->id, 'task_id' => $this->task->id, 'started_at' => now()]);
        // The other request's timer appears after this one looked for a running timer.
        $this->replaceMethod(TimeEntryRepositoryInterface::class, 'runningTimer', fn (): null => null);

        $this->postJson("/api/v1/tasks/{$this->task->id}/timer")->assertStatus(409);

        $this->assertSame(1, RunningTimer::count());
    }

    /** Review B2: Stop on a task only stops the timer running on that task. */
    public function test_stop_on_another_task_is_refused(): void
    {
        $other = $this->task(16);
        $this->postJson("/api/v1/tasks/{$other->id}/timer");
        $this->travel(5)->minutes();

        $this->postJson("/api/v1/tasks/{$this->task->id}/timer/stop")->assertUnprocessable();

        $this->assertSame($other->id, RunningTimer::sole()->task_id);
        Http::assertNotSent(fn (Request $r): bool => str_ends_with($r->url(), 'task.elapseditem.add.json'));
    }

    public function test_starting_a_timer_stops_and_logs_the_running_one(): void
    {
        $other = $this->task(16);
        $this->postJson("/api/v1/tasks/{$this->task->id}/timer");
        $this->travel(10)->minutes();

        $this->postJson("/api/v1/tasks/{$other->id}/timer")
            ->assertJsonPath('meta.timer.task_id', $other->id)
            ->assertJsonPath('meta.stopped_task.id', $this->task->id);

        $this->assertSame(600, $this->task->fresh()->time_spent);
        $this->assertSame($other->id, RunningTimer::sole()->task_id);
    }

    public function test_the_timer_keeps_running_when_bitrix_refuses_the_time(): void
    {
        $this->postJson("/api/v1/tasks/{$this->task->id}/timer");
        $this->travel(5)->minutes();
        $this->failure = 'refuse';

        $this->postJson("/api/v1/tasks/{$this->task->id}/timer/stop")->assertForbidden();

        $this->assertSame(1, RunningTimer::count());
    }

    public function test_the_people_on_the_task_log_time_but_only_change_their_own(): void
    {
        $viewOnly = Role::create(['name' => 'Viewer', 'display_name' => 'Viewer', 'description' => 'x']);
        $viewOnly->permissions()->sync(Permission::where('name', 'tasks.view')->pluck('id'));
        $assignee = $this->user(7, 'assignee', $viewOnly);
        $auditor = $this->user(8, 'auditor', $viewOnly);
        $this->task->forceFill(['assigned_to' => $assignee->id])->save();
        $this->task->auditors()->sync([$auditor->id]);
        $this->entry(15, 5, 600);
        $this->getJson("/api/v1/tasks/{$this->task->id}/time");
        $actorsEntry = TaskElapsedItem::sole();

        Sanctum::actingAs($auditor);
        $this->postJson("/api/v1/tasks/{$this->task->id}/time", ['hours' => 1, 'minutes' => 0])->assertForbidden();

        Sanctum::actingAs($assignee);
        $this->postJson("/api/v1/tasks/{$this->task->id}/time", ['hours' => 1, 'minutes' => 0])
            ->assertOk()
            ->assertJsonPath('data.0.can_edit', true)
            ->assertJsonPath('data.1.can_edit', false);
        $this->deleteJson("/api/v1/time-entries/{$actorsEntry->id}")->assertForbidden();
    }

    public function test_starting_the_timer_on_a_pending_task_starts_the_task_as_in_bitrix(): void
    {
        $this->postJson("/api/v1/tasks/{$this->task->id}/timer")->assertOk()->assertJsonPath('meta.timer.task_id', $this->task->id);

        $this->assertSame('in_progress', $this->task->fresh()->status);
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), 'tasks.task.start.json') && $r['taskId'] === 15 && $r['auth'] === 'actor-access');
    }

    public function test_an_accomplice_without_status_rights_starts_the_task_with_the_timer(): void
    {
        $viewOnly = Role::create(['name' => 'Viewer', 'display_name' => 'Viewer', 'description' => 'x']);
        $viewOnly->permissions()->sync(Permission::where('name', 'tasks.view')->pluck('id'));
        $accomplice = $this->user(7, 'assignee', $viewOnly);
        $this->task->accomplices()->sync([$accomplice->id]);
        Sanctum::actingAs($accomplice);

        $this->patchJson("/api/v1/tasks/{$this->task->id}/status", ['status' => 'in_progress'])->assertForbidden();
        $this->postJson("/api/v1/tasks/{$this->task->id}/timer")->assertOk();

        $this->assertSame('in_progress', $this->task->fresh()->status);
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), 'tasks.task.start.json') && $r['auth'] === 'assignee-access');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function statusesTheTimerKeeps(): iterable
    {
        yield 'in progress' => ['in_progress'];
        yield 'pending review' => ['review'];
        yield 'deferred' => ['deferred'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('statusesTheTimerKeeps')]
    public function test_the_timer_leaves_every_other_status_as_it_is(string $status): void
    {
        $this->task->forceFill(['status' => $status])->save();

        $this->postJson("/api/v1/tasks/{$this->task->id}/timer")->assertOk();

        $this->assertSame($status, $this->task->fresh()->status);
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'tasks.task.'));
    }

    public function test_the_timer_still_runs_when_bitrix_refuses_to_start_the_task(): void
    {
        $this->refusedMethod = 'tasks.task.start';

        $this->postJson("/api/v1/tasks/{$this->task->id}/timer")->assertOk()->assertJsonPath('meta.timer.task_id', $this->task->id);

        $this->assertSame('todo', $this->task->fresh()->status);
        $this->assertSame(1, RunningTimer::count());
    }

    public function test_a_completed_task_has_no_timer_until_reopened_but_takes_time_by_hand(): void
    {
        $this->task->forceFill(['status' => 'completed', 'completed_at' => now()])->save();

        $this->getJson("/api/v1/tasks/{$this->task->id}/time")
            ->assertJsonPath('meta.can_log', true)
            ->assertJsonPath('meta.can_start_timer', false);
        $this->postJson("/api/v1/tasks/{$this->task->id}/timer")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Reopen the task to start its timer.');
        $this->assertSame(0, RunningTimer::count());

        $this->postJson("/api/v1/tasks/{$this->task->id}/time", ['hours' => 0, 'minutes' => 30])->assertOk()->assertJsonPath('meta.time_spent', 1800);
    }

    public function test_completing_the_task_stops_every_timer_on_it_and_logs_each_in_its_owners_name(): void
    {
        // Both timers start in the same second, or one could run a second longer.
        $this->freezeSecond();
        $viewOnly = Role::create(['name' => 'Viewer', 'display_name' => 'Viewer', 'description' => 'x']);
        $assignee = $this->user(7, 'assignee', $viewOnly);
        $this->task->forceFill(['assigned_to' => $assignee->id])->save();
        $this->postJson("/api/v1/tasks/{$this->task->id}/timer");
        Sanctum::actingAs($assignee);
        $this->postJson("/api/v1/tasks/{$this->task->id}/timer");
        $this->travel(10)->minutes();

        Sanctum::actingAs($this->actor);
        $this->patchJson("/api/v1/tasks/{$this->task->id}/status", ['status' => 'completed'])->assertOk();

        $this->assertSame(0, RunningTimer::count());
        $this->assertSame(1200, $this->task->fresh()->time_spent);
        foreach (['actor-access', 'assignee-access'] as $token) {
            Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), 'task.elapseditem.add.json') && $r['auth'] === $token && $r['ARFIELDS']['SECONDS'] === 600);
        }
    }

    public function test_a_timer_whose_time_bitrix_refuses_keeps_running_and_the_task_still_completes(): void
    {
        $this->postJson("/api/v1/tasks/{$this->task->id}/timer");
        $this->travel(5)->minutes();
        $this->refusedMethod = 'task.elapseditem.add';

        $this->patchJson("/api/v1/tasks/{$this->task->id}/status", ['status' => 'completed'])->assertOk()->assertJsonPath('data.status', 'completed');

        $this->assertSame(1, RunningTimer::count());
    }

    public function test_a_local_task_follows_the_same_rules_without_bitrix(): void
    {
        $local = Project::forceCreate(['title' => 'Local', 'status' => 'active', 'owner_id' => $this->actor->id]);
        $task = Task::forceCreate([
            'title' => 'Local task', 'status' => 'todo', 'priority' => 'medium', 'project_id' => $local->id,
            'created_by' => $this->actor->id, 'assigned_to' => $this->actor->id, 'allow_time_tracking' => true,
        ]);

        $this->postJson("/api/v1/tasks/{$task->id}/timer")->assertOk();
        $this->assertSame('in_progress', $task->fresh()->status);
        $this->travel(3)->minutes();

        $this->patchJson("/api/v1/tasks/{$task->id}/status", ['status' => 'completed'])->assertOk();

        $this->assertSame(0, RunningTimer::count());
        $this->assertSame(180, $task->fresh()->time_spent);
        Http::assertNothingSent();
    }

    public function test_a_task_completed_in_bitrix_stops_our_timers_on_it_once(): void
    {
        $this->postJson("/api/v1/tasks/{$this->task->id}/timer")->assertOk();
        $this->travel(4)->minutes();

        dispatch_sync(new SyncBitrixTaskJob(15));
        $this->assertSame(1, RunningTimer::count(), 'Still open in Bitrix: the timer keeps running.');

        $this->bitrixStatus = '5';
        dispatch_sync(new SyncBitrixTaskJob(15));
        dispatch_sync(new SyncBitrixTaskJob(15));

        $this->assertSame('completed', $this->task->fresh()->status);
        $this->assertSame(0, RunningTimer::count());
        $this->assertSame(240, $this->task->fresh()->time_spent);
        $this->assertCount(1, Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), 'task.elapseditem.add.json')));
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), 'task.elapseditem.add.json') && $r['auth'] === 'actor-access' && $r['ARFIELDS']['SECONDS'] === 240);
    }

    public function test_deleting_a_task_logs_its_timers_time_before_bitrix_deletes_it(): void
    {
        $this->freezeSecond();
        $this->postJson("/api/v1/tasks/{$this->task->id}/timer")->assertOk();
        $this->travel(5)->minutes();

        $this->deleteJson("/api/v1/tasks/{$this->task->id}")->assertSuccessful();

        $this->assertSame(0, RunningTimer::count());
        $methods = Http::recorded()->map(fn (array $pair): string => basename(parse_url($pair[0]->url(), PHP_URL_PATH), '.json'))->all();
        $logged = array_search('task.elapseditem.add', $methods, true);
        $this->assertNotFalse($logged);
        $this->assertGreaterThan($logged, array_search('tasks.task.delete', $methods, true), 'Time is logged before Bitrix deletes the task.');
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), 'task.elapseditem.add.json') && $r['auth'] === 'actor-access' && $r['ARFIELDS']['SECONDS'] === 300);
    }

    public function test_a_timer_whose_time_bitrix_refuses_is_dropped_with_its_deleted_task(): void
    {
        $this->postJson("/api/v1/tasks/{$this->task->id}/timer")->assertOk();
        $this->travel(5)->minutes();
        $this->refusedMethod = 'task.elapseditem.add';

        $this->deleteJson("/api/v1/tasks/{$this->task->id}")->assertSuccessful();

        $this->assertSoftDeleted($this->task);
        $this->assertSame(0, RunningTimer::count(), 'A restored task must not bring back a timer that ran while it was deleted.');
    }

    public function test_a_task_gone_from_bitrix_drops_its_timers_without_logging(): void
    {
        $this->postJson("/api/v1/tasks/{$this->task->id}/timer")->assertOk();
        $this->travel(5)->minutes();

        resolve(TaskServiceInterface::class)->removeGoneFromBitrix($this->task);

        $this->assertSame(0, RunningTimer::count());
        Http::assertNotSent(fn (Request $r): bool => str_ends_with($r->url(), 'task.elapseditem.add.json'));
    }

    public function test_deleting_a_project_drops_the_timers_on_its_tasks(): void
    {
        $this->postJson("/api/v1/tasks/{$this->task->id}/timer")->assertOk();

        resolve(ProjectRepositoryInterface::class)->delete($this->project);

        $this->assertSame(0, RunningTimer::count());
    }

    public function test_the_nightly_pass_brings_in_every_tasks_time_log(): void
    {
        $this->entry(15, 5, 900);

        dispatch_sync(new ImportBitrixTimeJob);

        $this->assertSame(900, $this->task->fresh()->time_spent);
    }

    private function user(int $bitrixId, string $name, Role $role): User
    {
        $user = User::factory()->create(['bitrix_user_id' => $bitrixId]);
        $user->roles()->attach($role);
        $this->giveBitrixToken($user, new BitrixToken("{$name}-access", "{$name}-refresh", CarbonImmutable::now()->addHour()));

        return $user;
    }

    private function task(int $bitrixId, bool $tracking = true): Task
    {
        return Task::forceCreate([
            'title' => "Task {$bitrixId}", 'status' => 'todo', 'priority' => 'medium', 'project_id' => $this->project->id,
            'created_by' => $this->actor->id, 'assigned_to' => $this->actor->id, 'bitrix_task_id' => $bitrixId,
            'allow_time_tracking' => $tracking,
        ]);
    }

    private function bitrix(string $method, array $data): mixed
    {
        $id = (int) ($data['ITEMID'] ?? 0);
        $mine = fn ($taskId): array => array_values(array_filter($this->log, fn (array $e): bool => $e['TASK_ID'] === (string) $taskId));

        return match ($method) {
            'task.elapseditem.getlist' => $mine($data['TASKID']),
            'task.elapseditem.add' => $this->entry((int) $data['TASKID'], self::TOKENS[$data['auth']], $data['ARFIELDS']['SECONDS'], $data['ARFIELDS']['COMMENT_TEXT']),
            'task.elapseditem.update' => (bool) ($this->log[$id] = [...$this->log[$id], 'SECONDS' => (string) $data['ARFIELDS']['SECONDS'], 'COMMENT_TEXT' => $data['ARFIELDS']['COMMENT_TEXT']]),
            'task.elapseditem.delete' => (function () use ($id): true {
                unset($this->log[$id]);

                return true;
            })(),
            'tasks.task.add' => ['task' => ['id' => '99', 'status' => '2']],
            'tasks.task.start' => ['task' => ['id' => (string) $data['taskId'], 'status' => '3']],
            'tasks.task.complete' => ['task' => ['id' => (string) $data['taskId'], 'status' => '5']],
            'tasks.task.get' => ['task' => [
                'id' => '15', 'title' => 'Task 15', 'status' => $this->bitrixStatus, 'priority' => '1', 'createdBy' => '5', 'responsibleId' => '5',
                'groupId' => '3', 'allowTimeTracking' => 'Y', 'timeSpentInLogs' => (string) array_sum(array_column($mine(15), 'SECONDS')),
                'closedDate' => $this->bitrixStatus === '5' ? '2026-12-17T10:00:00+00:00' : null,
            ]],
            // Batch commands arrive as "method?query".
            'batch' => ['result' => array_map(function (string $cmd) use ($mine): array {
                parse_str((string) parse_url($cmd, PHP_URL_QUERY), $params);

                return $mine($params['TASKID']);
            }, $data['cmd']), 'result_error' => []],
            default => true,
        };
    }

    private function entry(int $taskId, int $userId, int $seconds, string $comment = ''): int
    {
        $id = $this->nextId++;
        $this->log[$id] = ['ID' => (string) $id, 'TASK_ID' => (string) $taskId, 'USER_ID' => (string) $userId, 'SECONDS' => (string) $seconds,
            'COMMENT_TEXT' => $comment, 'CREATED_DATE' => '2026-11-16T11:23:52+00:00', 'DATE_START' => '2026-11-16T08:23:52+00:00'];

        return $id;
    }
}
