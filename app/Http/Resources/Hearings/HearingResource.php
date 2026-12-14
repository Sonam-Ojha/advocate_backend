<?php

namespace App\Http\Resources\Hearings;

use App\Models\Hearing;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A hearing as the practice sees it. Clients get ClientHearingResource
 * (no preparation notes). Pass `forClient()` to leave advocate-only fields out.
 *
 * @mixin Hearing
 */
class HearingResource extends JsonResource
{
    private bool $client = false;

    public function forClient(): static
    {
        $this->client = true;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Hearing $hearing */
        $hearing = $this->resource;
        $link = fn (?Hearing $other) => $other ? [
            'uuid' => $other->uuid,
            'hearing_date' => $other->hearing_date->toDateString(),
            'status' => $other->status->value,
        ] : null;

        return [
            'uuid' => $hearing->uuid,
            'case' => $hearing->relationLoaded('legalCase') && $hearing->legalCase ? [
                'uuid' => $hearing->legalCase->uuid,
                'title' => $hearing->legalCase->title,
                'case_number' => $hearing->legalCase->case_number,
            ] : null,
            'hearing_date' => $hearing->hearing_date->toDateString(),
            'hearing_time' => $hearing->time(),
            'court_name' => $hearing->court_name,
            'courtroom' => $hearing->courtroom,
            'judge_name' => $hearing->judge_name,
            'purpose' => $hearing->purpose,
            'notes' => $this->when(! $this->client, $hearing->notes),
            'status' => $hearing->status->value,
            // Phase 08: the member attending the hearing (advocates only).
            'assignee' => $this->when(! $this->client, fn () => $hearing->relationLoaded('assignee') && $hearing->assignee
                ? ['uuid' => $hearing->assignee->uuid, 'name' => $hearing->assignee->name]
                : null),
            'outcome' => $hearing->outcome,
            'adjournment_reason' => $hearing->adjournment_reason,
            'outcome_recorded_at' => $hearing->outcome_recorded_at?->toIso8601String(),
            'previous' => $hearing->relationLoaded('previous') ? $link($hearing->previous) : null,
            'next' => $hearing->relationLoaded('next') ? $link($hearing->next) : null,
            'created_at' => $hearing->created_at?->toIso8601String(),
            'updated_at' => $hearing->updated_at?->toIso8601String(),
        ];
    }
}
