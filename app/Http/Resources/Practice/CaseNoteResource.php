<?php

namespace App\Http\Resources\Practice;

use App\Models\CaseNote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CaseNote
 */
class CaseNoteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var CaseNote $note */
        $note = $this->resource;

        return [
            'uuid' => $note->uuid,
            'body' => $note->body,
            'visibility' => $note->visibility?->value,
            'author' => $note->author ? ['name' => $note->author->name] : null,
            'can_edit' => $request->user()?->id === $note->author_id,
            'created_at' => $note->created_at?->toIso8601String(),
            'updated_at' => $note->updated_at?->toIso8601String(),
        ];
    }
}
