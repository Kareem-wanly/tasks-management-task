<?php

declare(strict_types=1);

use App\Enums\OutboundOpAction;
use App\Enums\OutboundOpEntity;
use App\Enums\OutboundOpStatus;
use App\Models\BitrixOutboundOp;
use App\Models\Permission;
use App\Models\Project;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/*
 * The `bitrix` block of tasks and projects (link to Bitrix24, conflict flag)
 * and the conflicts list of the sync status page.
 */

beforeEach(function (): void {
    $this->seed();
    config(['bitrix.portal' => 'portal.test']);
    Http::preventStrayRequests();
    Http::fake();

    $this->admin = User::factory()->create();
    $this->admin->roles()->attach(Role::where('name', 'Administrator')->first());
    Sanctum::actingAs($this->admin);
});

function linkedTask(?int $bitrixId, array $attributes = []): Task
{
    return Task::forceCreate([
        'title' => 'Linked', 'status' => 'todo', 'priority' => 'medium', 'project_id' => null,
        'created_by' => test()->admin->id, 'assigned_to' => test()->admin->id, 'bitrix_task_id' => $bitrixId, ...$attributes,
    ]);
}

function sentOp(OutboundOpEntity $entity, int $bitrixId, OutboundOpStatus $status, int $daysAgo = 0, ?User $by = null): BitrixOutboundOp
{
    $op = BitrixOutboundOp::create([
        'entity' => $entity, 'bitrix_id' => $bitrixId, 'action' => OutboundOpAction::Update,
        'fingerprint' => null, 'status' => $status, 'user_id' => ($by ?? test()->admin)->id,
    ]);
    $op->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

    return $op;
}

describe('the bitrix block', function (): void {
    it('is null for a local-only task', function (): void {
        $task = linkedTask(null);

        $this->getJson("/api/v1/tasks/{$task->id}")->assertOk()->assertJsonPath('data.bitrix', null);
    });

    it('links a Bitrix24 task to its page', function (): void {
        $task = linkedTask(15);

        $this->getJson("/api/v1/tasks/{$task->id}")->assertOk()->assertJsonPath('data.bitrix', [
            'id' => 15,
            'url' => 'https://portal.test/company/personal/user/0/tasks/task/view/15/',
            'conflict_at' => null,
        ]);
    });

    it('has no url when no portal is configured', function (): void {
        config(['bitrix.portal' => null]);
        $task = linkedTask(15);

        $this->getJson("/api/v1/tasks/{$task->id}")->assertOk()->assertJsonPath('data.bitrix.url', null);
    });

    it('flags a task whose latest change ended in a conflict', function (): void {
        $task = linkedTask(15);
        $op = sentOp(OutboundOpEntity::Task, 15, OutboundOpStatus::Conflict, daysAgo: 2);

        $this->getJson("/api/v1/tasks/{$task->id}")->assertOk()
            ->assertJsonPath('data.bitrix.conflict_at', $op->created_at?->toIso8601String());
    });

    it('clears the flag after a later confirmed change', function (): void {
        $task = linkedTask(15);
        sentOp(OutboundOpEntity::Task, 15, OutboundOpStatus::Conflict, daysAgo: 2);
        sentOp(OutboundOpEntity::Task, 15, OutboundOpStatus::Confirmed, daysAgo: 1);

        $this->getJson("/api/v1/tasks/{$task->id}")->assertOk()->assertJsonPath('data.bitrix.conflict_at', null);
    });

    it('stops flagging a conflict older than a week', function (): void {
        $task = linkedTask(15);
        sentOp(OutboundOpEntity::Task, 15, OutboundOpStatus::Conflict, daysAgo: BitrixOutboundOp::CONFLICT_SHOWN_DAYS + 1);

        $this->getJson("/api/v1/tasks/{$task->id}")->assertOk()->assertJsonPath('data.bitrix.conflict_at', null);
    });

    it('does not take a conflict on a group with the same Bitrix ID for the task', function (): void {
        $task = linkedTask(15);
        sentOp(OutboundOpEntity::Project, 15, OutboundOpStatus::Conflict);

        $this->getJson("/api/v1/tasks/{$task->id}")->assertOk()->assertJsonPath('data.bitrix.conflict_at', null);
    });

    it('links and flags a Bitrix24 project', function (): void {
        $project = Project::factory()->create(['owner_id' => $this->admin->id]);
        $project->forceFill(['bitrix_group_id' => 40])->save();
        sentOp(OutboundOpEntity::Project, 40, OutboundOpStatus::Conflict);

        $this->getJson("/api/v1/projects/{$project->id}")->assertOk()
            ->assertJsonPath('data.bitrix.id', 40)
            ->assertJsonPath('data.bitrix.url', 'https://portal.test/workgroups/group/40/')
            ->assertJsonPath('data.bitrix.conflict_at', fn (?string $at): bool => $at !== null);
    });

    it('loads the conflicts of a task list in one query', function (): void {
        foreach (range(1, 5) as $bitrixId) {
            linkedTask($bitrixId, ['title' => 'Conflicted batch']);
            sentOp(OutboundOpEntity::Task, $bitrixId, OutboundOpStatus::Conflict);
        }

        DB::enableQueryLog();
        $tasks = $this->getJson('/api/v1/tasks?search=Conflicted+batch')->assertOk()->json('data');
        $flagged = array_filter($tasks, fn (array $task): bool => ($task['bitrix']['conflict_at'] ?? null) !== null);
        expect($flagged)->toHaveCount(5);
        $opQueries = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'bitrix_outbound_ops'));

        expect($opQueries)->toHaveCount(1);
    });
});

describe('the conflicts list', function (): void {
    it('is closed to users without the permission', function (): void {
        $member = User::factory()->create();
        $member->roles()->attach(Role::where('name', 'Member')->first());
        Sanctum::actingAs($member);

        $this->getJson('/api/v1/bitrix/sync/conflicts')->assertForbidden();
    });

    it('is open to a role with bitrix_sync.manage', function (): void {
        $role = Role::create(['name' => 'conflicts_'.uniqid(), 'display_name' => 'Sync', 'description' => 'x']);
        $role->permissions()->sync(Permission::where('name', 'bitrix_sync.manage')->pluck('id'));
        $manager = User::factory()->create();
        $manager->roles()->attach($role);
        Sanctum::actingAs($manager);

        $this->getJson('/api/v1/bitrix/sync/conflicts')->assertOk();
    });

    it('lists recent conflicts newest first, with the local record and who made the change', function (): void {
        $task = linkedTask(15, ['title' => 'Quarterly report']);
        $older = sentOp(OutboundOpEntity::Task, 15, OutboundOpStatus::Conflict, daysAgo: 3);
        $newer = sentOp(OutboundOpEntity::Project, 99, OutboundOpStatus::Conflict, daysAgo: 1);
        sentOp(OutboundOpEntity::Task, 15, OutboundOpStatus::Confirmed);

        $this->getJson('/api/v1/bitrix/sync/conflicts')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $newer->id)
            ->assertJsonPath('data.0.record', null)
            ->assertJsonPath('data.0.bitrix_url', 'https://portal.test/workgroups/group/99/')
            ->assertJsonPath('data.1.id', $older->id)
            ->assertJsonPath('data.1.entity', 'task')
            ->assertJsonPath('data.1.record', ['id' => $task->id, 'title' => 'Quarterly report'])
            ->assertJsonPath('data.1.user.id', $this->admin->id);
    });

    it('looks back only the given number of days', function (): void {
        sentOp(OutboundOpEntity::Task, 15, OutboundOpStatus::Conflict, daysAgo: 3);
        sentOp(OutboundOpEntity::Task, 16, OutboundOpStatus::Conflict, daysAgo: 10);

        $this->getJson('/api/v1/bitrix/sync/conflicts')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/bitrix/sync/conflicts?days=14')->assertOk()->assertJsonCount(2, 'data');
    });

    it('bounds the days it looks back', function (int|string $days): void {
        $this->getJson("/api/v1/bitrix/sync/conflicts?days={$days}")->assertUnprocessable()->assertJsonValidationErrors('days');
    })->with([0, 31, 'week']);
});
