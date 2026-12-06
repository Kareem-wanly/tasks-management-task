<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\OutboundOpEntity;
use App\Http\Resources\Concerns\DescribesBitrixLink;
use App\Models\BitrixOutboundOp;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of our changes that someone changed in Bitrix24 right after us,
 * with the local record (null when it is not here) and a link to Bitrix24.
 *
 * @property BitrixOutboundOp $resource
 */
final class BitrixConflictResource extends JsonResource
{
    use DescribesBitrixLink;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $op = $this->resource;
        $isTask = $op->entity === OutboundOpEntity::Task;
        $record = $isTask ? $op->task : $op->project;

        return [
            'id' => $op->id,
            'entity' => $op->entity->value,
            'action' => $op->action->value,
            'bitrix_id' => $op->bitrix_id,
            'bitrix_url' => $this->bitrixUrl(sprintf($isTask ? self::BITRIX_TASK_PATH : self::BITRIX_GROUP_PATH, $op->bitrix_id)),
            'record' => $record === null ? null : ['id' => $record->id, 'title' => $record->title],
            // Null once the user who made the change is deleted.
            'user' => $op->user === null ? null : new UserOptionResource($op->user),
            'created_at' => $op->created_at?->toIso8601String(),
        ];
    }
}
