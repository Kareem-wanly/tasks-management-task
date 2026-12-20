<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A user in a list or picker: who, nothing more.
 *
 * @property User $resource
 */
final class UserOptionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'email' => $this->resource->email,
            // A task without a project goes to Bitrix24: only its users can take it.
            'is_bitrix_user' => $this->resource->bitrix_user_id !== null,
        ];
    }
}
