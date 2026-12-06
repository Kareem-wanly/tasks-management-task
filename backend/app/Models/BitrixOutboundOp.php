<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OutboundOpAction;
use App\Enums\OutboundOpEntity;
use App\Enums\OutboundOpStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change we sent to Bitrix24 (step 3.5). Bitrix echoes it back as an
 * event: matching the fingerprint confirms it; a different record within
 * the window means someone changed it in Bitrix right after us (conflict).
 * Stored and queried through BitrixOutboundOpRepository.
 *
 * @property OutboundOpEntity $entity
 * @property OutboundOpAction $action
 * @property OutboundOpStatus $status
 * @property int $bitrix_id
 * @property int|null $user_id
 * @property CarbonImmutable|null $created_at
 */
class BitrixOutboundOp extends Model
{
    /** How long after sending an incoming event is taken as the echo of our change. */
    public const WINDOW_SECONDS = 60;

    /** How long a conflict stays flagged on the task or project. */
    public const CONFLICT_SHOWN_DAYS = 7;

    protected $fillable = ['entity', 'bitrix_id', 'action', 'fingerprint', 'status', 'user_id'];

    protected $casts = [
        'entity' => OutboundOpEntity::class,
        'action' => OutboundOpAction::class,
        'status' => OutboundOpStatus::class,
    ];

    public function isDelete(): bool
    {
        return $this->action === OutboundOpAction::Delete;
    }

    /** A conflict recent enough to flag on the record (a later confirmed change clears it). */
    public function isRecentConflict(): bool
    {
        return $this->status === OutboundOpStatus::Conflict
            && $this->created_at !== null
            && $this->created_at->greaterThanOrEqualTo(now()->subDays(self::CONFLICT_SHOWN_DAYS));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The local task, for an op on a task (see entity).
     *
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'bitrix_id', 'bitrix_task_id');
    }

    /**
     * The local project, for an op on a group (see entity).
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'bitrix_id', 'bitrix_group_id');
    }
}
