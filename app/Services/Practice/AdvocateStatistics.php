<?php

namespace App\Services\Practice;

use App\Enums\CaseStatus;
use App\Enums\PlatformRole;
use App\Models\AdvocateStatistic;
use App\Models\Client;
use App\Models\ClientInvitation;
use App\Models\LegalCase;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Advocate-wise case and client counts (advocate_statistics), kept for the
 * Super Admin analytics of a later phase. Always recomputed from the source
 * tables (never incremented), so a missed refresh is corrected by the next
 * one and by the nightly legalworkspace:refresh-advocate-statistics.
 */
class AdvocateStatistics
{
    public function refresh(int $advocateId): AdvocateStatistic
    {
        $cases = LegalCase::query()
            ->where('advocate_id', $advocateId)
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN archived_at IS NULL THEN 1 ELSE 0 END) AS open_total')
            ->selectRaw('SUM(CASE WHEN archived_at IS NULL AND status = ? THEN 1 ELSE 0 END) AS active', [CaseStatus::Active->value])
            ->selectRaw('SUM(CASE WHEN archived_at IS NULL AND status = ? THEN 1 ELSE 0 END) AS pending', [CaseStatus::Pending->value])
            ->selectRaw('SUM(CASE WHEN archived_at IS NULL AND status = ? THEN 1 ELSE 0 END) AS closed', [CaseStatus::Closed->value])
            ->toBase()->first();

        $clients = Client::query()
            ->where('advocate_id', $advocateId)
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN archived_at IS NULL THEN 1 ELSE 0 END) AS open_total')
            ->selectRaw('SUM(CASE WHEN archived_at IS NULL AND user_id IS NOT NULL THEN 1 ELSE 0 END) AS with_portal')
            ->toBase()->first();

        $invitations = ClientInvitation::query()
            ->where('invited_by', $advocateId)
            ->selectRaw('COUNT(*) AS sent')
            ->selectRaw('SUM(CASE WHEN accepted_at IS NOT NULL THEN 1 ELSE 0 END) AS accepted')
            ->toBase()->first();

        $caseTotal = (int) $cases->total;
        $caseOpen = (int) $cases->open_total;
        $clientTotal = (int) $clients->total;
        $clientOpen = (int) $clients->open_total;

        return AdvocateStatistic::query()->updateOrCreate(['advocate_id' => $advocateId], [
            'cases_total' => $caseOpen,
            'cases_active' => (int) $cases->active,
            'cases_pending' => (int) $cases->pending,
            'cases_closed' => (int) $cases->closed,
            'cases_archived' => $caseTotal - $caseOpen,
            'clients_total' => $clientOpen,
            'clients_archived' => $clientTotal - $clientOpen,
            'clients_with_portal' => (int) $clients->with_portal,
            'invitations_sent' => (int) $invitations->sent,
            'invitations_accepted' => (int) $invitations->accepted,
            'refreshed_at' => now(),
        ]);
    }

    /** Recomputes the row of every advocate, and of anyone who owns practice records. Returns the count. */
    public function refreshAll(): int
    {
        $ids = User::role(PlatformRole::Advocate->value)->pluck('id')
            ->merge(DB::table('cases')->distinct()->pluck('advocate_id'))
            ->merge(DB::table('clients')->distinct()->pluck('advocate_id'))
            ->merge(DB::table('client_invitations')->distinct()->pluck('invited_by'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values();

        foreach ($ids as $id) {
            $this->refresh($id);
        }

        return $ids->count();
    }
}
