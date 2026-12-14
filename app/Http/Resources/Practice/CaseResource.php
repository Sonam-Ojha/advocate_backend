<?php

namespace App\Http\Resources\Practice;

use App\Models\Client;
use App\Models\LegalCase;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A case as the practice sees it (advocates only). Clients get
 * ClientCaseResource, which leaves out advocate-only fields.
 *
 * @mixin LegalCase
 */
class CaseResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var LegalCase $case */
        $case = $this->resource;

        return [
            'uuid' => $case->uuid,
            'title' => $case->title,
            'case_number' => $case->case_number,
            'cnr_number' => $case->cnr_number,
            'filing_year' => $case->filing_year,
            'category' => $case->category?->value,
            'case_type' => $case->case_type,
            'court_name' => $case->court_name,
            'court_location' => $case->court_location,
            'judge_name' => $case->judge_name,
            'petitioner' => $case->petitioner,
            'respondent' => $case->respondent,
            'opposing_advocate' => $case->opposing_advocate,
            'client_side' => $case->client_side?->value,
            'status' => $case->status?->value,
            'priority' => $case->priority?->value,
            'filed_on' => $case->filed_on?->toDateString(),
            'next_hearing_date' => $case->next_hearing_date?->toDateString(),
            'description' => $case->description,
            'archived' => $case->isArchived(),
            'archived_at' => $case->archived_at?->toIso8601String(),
            'advocate' => $case->relationLoaded('advocate') && $case->advocate
                ? ['uuid' => $case->advocate->uuid, 'name' => $case->advocate->name]
                : null,
            // Phase 08: case team (members working on the case besides the responsible advocate).
            'team' => $this->whenLoaded('team', fn () => $case->team->map(fn ($member) => [
                'uuid' => $member->uuid,
                'name' => $member->name,
            ])->values()->all()),
            'clients' => $this->whenLoaded('clients', fn () => $case->clients->map(fn (Client $client) => [
                'uuid' => $client->uuid,
                'name' => $client->name,
                'phone' => $client->phone,
                'archived' => $client->isArchived(),
            ])->values()->all()),
            'acts' => $this->whenLoaded('acts', fn () => $case->acts->map(fn ($act) => [
                'act' => $act->act,
                'sections' => $act->sections,
            ])->values()->all()),
            'created_at' => $case->created_at?->toIso8601String(),
            'updated_at' => $case->updated_at?->toIso8601String(),
        ];
    }
}
