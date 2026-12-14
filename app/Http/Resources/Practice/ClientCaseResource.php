<?php

namespace App\Http\Resources\Practice;

use App\Models\LegalCase;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A case as a client sees it in the client portal. Leaves out priority,
 * the advocate's description, the other clients on the case and anything
 * internal; private notes and advocate-only timeline entries are never
 * loaded for clients.
 *
 * @mixin LegalCase
 */
class ClientCaseResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var LegalCase $case */
        $case = $this->resource;
        $advocate = $case->relationLoaded('advocate') ? $case->advocate : null;
        $practice = $case->relationLoaded('organization') ? $case->organization : null;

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
            'filed_on' => $case->filed_on?->toDateString(),
            'next_hearing_date' => $case->next_hearing_date?->toDateString(),
            'advocate' => $advocate ? [
                'name' => $advocate->name,
                'phone' => $advocate->phone,
                'email' => $advocate->email,
                'practice' => $practice?->name,
            ] : null,
            'acts' => $this->whenLoaded('acts', fn () => $case->acts->map(fn ($act) => [
                'act' => $act->act,
                'sections' => $act->sections,
            ])->values()->all()),
            'updated_at' => $case->updated_at?->toIso8601String(),
        ];
    }
}
