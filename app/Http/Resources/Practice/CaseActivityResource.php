<?php

namespace App\Http\Resources\Practice;

use App\Models\CaseActivity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Timeline entry. `type` + `properties` are phrased by the apps in the
 * reader's language; `title`/`description` are the advocate's own words
 * (events only).
 *
 * @mixin CaseActivity
 */
class CaseActivityResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var CaseActivity $activity */
        $activity = $this->resource;

        return [
            'uuid' => $activity->uuid,
            'type' => $activity->type?->value,
            'client_visible' => $activity->client_visible,
            'title' => $activity->title,
            'description' => $activity->description,
            'properties' => (object) ($activity->properties ?? []),
            'actor' => $activity->actor ? ['name' => $activity->actor->name] : null,
            'occurred_at' => $activity->occurred_at?->toIso8601String(),
        ];
    }
}
