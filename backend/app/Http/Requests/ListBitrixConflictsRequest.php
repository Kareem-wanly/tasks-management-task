<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesActor;
use App\Models\BitrixOutboundOp;
use App\Models\BitrixSyncCursor;
use Illuminate\Foundation\Http\FormRequest;

/** Lists our changes that ended in a conflict with Bitrix24. Same permission as the status page. */
final class ListBitrixConflictsRequest extends FormRequest
{
    use ResolvesActor;

    public const MAX_DAYS = 30;

    public function authorize(): bool
    {
        return $this->actor()->can('manage', BitrixSyncCursor::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'days' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_DAYS],
        ];
    }

    /** How far back to look; a week (how long a conflict stays flagged) when not given. */
    public function days(): int
    {
        return $this->integer('days', BitrixOutboundOp::CONFLICT_SHOWN_DAYS);
    }
}
