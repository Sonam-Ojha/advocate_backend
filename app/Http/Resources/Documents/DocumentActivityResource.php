<?php

namespace App\Http\Resources\Documents;

use App\Models\DocumentActivity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DocumentActivity
 */
class DocumentActivityResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var DocumentActivity $a */
        $a = $this->resource;

        return [
            'uuid' => $a->uuid,
            'type' => $a->type->value,
            'properties' => $a->properties ?? (object) [],
            'actor' => $a->actor ? ['name' => $a->actor->name, 'role' => $a->actor_role] : null,
            'occurred_at' => $a->occurred_at?->toIso8601String(),
        ];
    }
}
