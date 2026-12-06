<?php

declare(strict_types=1);

namespace App\Http\Resources\Concerns;

use App\Models\BitrixOutboundOp;
use Illuminate\Database\Eloquent\Model;

/**
 * The `bitrix` block of a task or project: where it lives in Bitrix24 and
 * whether our last change there ended in a conflict. Null for local-only
 * records. The conflict needs the record's latestBitrixOp relation loaded
 * (the repositories do it); without it, conflict_at is null.
 */
trait DescribesBitrixLink
{
    public const BITRIX_TASK_PATH = 'company/personal/user/0/tasks/task/view/%d/';

    public const BITRIX_GROUP_PATH = 'workgroups/group/%d/';

    /** @return array{id: int, url: string|null, conflict_at: string|null}|null */
    protected function bitrixLink(Model $record, ?int $bitrixId, string $path): ?array
    {
        if ($bitrixId === null) {
            return null;
        }

        return [
            'id' => $bitrixId,
            'url' => $this->bitrixUrl(sprintf($path, $bitrixId)),
            'conflict_at' => $this->conflictAt($record),
        ];
    }

    private function bitrixUrl(string $path): ?string
    {
        $portal = config('bitrix.portal');

        return is_string($portal) && $portal !== '' ? "https://{$portal}/{$path}" : null;
    }

    private function conflictAt(Model $record): ?string
    {
        if (! $record->relationLoaded('latestBitrixOp')) {
            return null;
        }

        $op = $record->getRelation('latestBitrixOp');

        return $op instanceof BitrixOutboundOp && $op->isRecentConflict() ? $op->created_at?->toIso8601String() : null;
    }
}
