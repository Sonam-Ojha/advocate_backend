<?php

namespace App\Services\Search\Providers;

use App\Models\Hearing;
use App\Models\LegalCase;
use App\Services\Hearings\HearingAccess;
use App\Services\Preferences\Capabilities;
use App\Services\Search\BaseProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Hearings (HearingAccess: they follow the case; clients only on their linked cases). Matched on
 * the case title / number, court, courtroom and purpose; never on the private notes.
 */
class HearingSearch extends BaseProvider
{
    public function __construct(private readonly HearingAccess $hearings) {}

    public function type(): string
    {
        return 'hearings';
    }

    public function roles(): array
    {
        return [Capabilities::ADVOCATE, Capabilities::CLIENT];
    }

    public function available(Capabilities $can): bool
    {
        return $can->isClient() || $can->practice !== null;
    }

    public function query(Capabilities $can, string $term): Builder
    {
        $base = $can->isClient() ? $this->hearings->forClient($can->user) : $this->hearings->hearings($can->practice);
        $cases = LegalCase::query()->select('cases.id')
            ->where(fn (Builder $w) => $this->orLike($w, ['cases.title', 'cases.case_number'], $term));

        return $base
            ->with('legalCase')
            ->where(function (Builder $w) use ($term, $cases) {
                $this->orLike($w, ['hearings.court_name', 'hearings.courtroom', 'hearings.purpose'], $term);
                $w->orWhereIn('hearings.case_id', $cases);
            })
            ->orderByDesc('hearings.hearing_date')
            ->orderByDesc('hearings.id');
    }

    public function item(Model $row, Capabilities $can): array
    {
        /** @var Hearing $row */
        $case = $row->legalCase;
        $date = $row->hearing_date->toDateString();

        return $this->make($row->uuid, (string) ($case?->title ?? ''), $date, [
            'date' => $date,
            'time' => $row->time(),
            'status' => $row->status->value,
            'court_name' => $row->court_name,
            'courtroom' => $row->courtroom,
            'purpose' => $row->purpose,
            'case' => $case ? ['uuid' => $case->uuid, 'title' => $case->title, 'case_number' => $case->case_number] : null,
        ], ['type' => 'hearing', 'hearing' => $row->uuid, ...($case ? ['case' => $case->uuid] : [])]);
    }
}
