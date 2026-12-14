<?php

namespace App\Services\Search\Providers;

use App\Models\LegalCase;
use App\Services\Practice\ClientPortalAccess;
use App\Services\Practice\PracticeAccess;
use App\Services\Preferences\Capabilities;
use App\Services\Search\BaseProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Cases. Advocates: PracticeAccess (selected practice; members without practice.view_all only
 * their own and their case team's), archived ones last. Clients: ClientPortalAccess (cases linked
 * to their account, never archived ones, never the other clients on a case).
 */
class CaseSearch extends BaseProvider
{
    /** The columns GET /cases?q= searches (and the client case page shows). */
    private const COLUMNS = [
        'cases.title', 'cases.case_number', 'cases.cnr_number', 'cases.petitioner', 'cases.respondent',
        'cases.court_name', 'cases.case_type',
    ];

    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly ClientPortalAccess $portal,
    ) {}

    public function type(): string
    {
        return 'cases';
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
        $query = $can->isClient()
            ? $this->portal->cases($can->user)
            : $this->practice->cases($can->practice)->with('clients');

        return $query
            ->where(fn (Builder $w) => $this->orLike($w, self::COLUMNS, $term))
            ->orderByRaw('CASE WHEN cases.archived_at IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('cases.updated_at')
            ->orderByDesc('cases.id');
    }

    public function item(Model $row, Capabilities $can): array
    {
        /** @var LegalCase $row */
        $meta = [
            'case_number' => $row->case_number,
            'status' => $row->status?->value,
            'court_name' => $row->court_name,
            'next_hearing_date' => $row->next_hearing_date?->toDateString(),
        ];
        if (! $can->isClient()) {
            $meta['clients'] = $row->clients->pluck('name')->values()->all();
            $meta['archived'] = $row->archived_at !== null;
        }

        return $this->make($row->uuid, (string) $row->title, $row->case_number, $meta, ['type' => 'case', 'case' => $row->uuid]);
    }
}
