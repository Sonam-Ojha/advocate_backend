<?php

namespace App\Services\Chambers;

use App\Enums\CaseStatus;
use App\Enums\ChamberInvitationStatus;
use App\Enums\HearingStatus;
use App\Enums\MembershipRole;
use App\Enums\MembershipStatus;
use App\Enums\OrganizationType;
use App\Enums\TaskStatus;
use App\Models\ChamberActivity;
use App\Models\ChamberInvitation;
use App\Models\ChamberStatistic;
use App\Models\Client;
use App\Models\Document;
use App\Models\Hearing;
use App\Models\LegalCase;
use App\Models\Organization;
use App\Models\Task;
use Illuminate\Support\Facades\DB;

/**
 * Per-chamber counters for Super Admin analytics (Phase 15). Recomputed from
 * the source tables after member, invitation and assignment changes and
 * nightly (legalworkspace:refresh-chamber-statistics), so they never drift.
 * Counts only: no names, titles or contact details.
 */
class ChamberStatistics
{
    public function refresh(Organization $organization): ?ChamberStatistic
    {
        if ($organization->type !== OrganizationType::Chamber) {
            return null;
        }
        $id = $organization->id;

        $roles = DB::table('organization_user')
            ->where('organization_id', $id)
            ->where('status', MembershipStatus::Active->value)
            ->selectRaw('role, COUNT(*) as total')
            ->groupBy('role')
            ->pluck('total', 'role');
        $invitations = ChamberInvitation::query()
            ->where('organization_id', $id)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');
        $today = now($organization->timezone ?: (string) config('legalworkspace.practice.default_timezone'))->toDateString();

        return ChamberStatistic::query()->updateOrCreate(['organization_id' => $id], [
            'members' => (int) $roles->sum(),
            'senior_advocates' => (int) ($roles[MembershipRole::SeniorAdvocate->value] ?? 0),
            'advocates' => (int) ($roles[MembershipRole::Advocate->value] ?? 0),
            'junior_advocates' => (int) ($roles[MembershipRole::JuniorAdvocate->value] ?? 0),
            'staff' => (int) ($roles[MembershipRole::Staff->value] ?? 0),
            'clients' => Client::query()->where('organization_id', $id)->whereNull('archived_at')->count(),
            'cases' => LegalCase::query()->where('organization_id', $id)->whereNull('archived_at')->count(),
            'active_cases' => LegalCase::query()->where('organization_id', $id)->whereNull('archived_at')->where('status', CaseStatus::Active->value)->count(),
            'hearings_upcoming' => Hearing::query()->where('organization_id', $id)->where('status', HearingStatus::Scheduled->value)->whereDate('hearing_date', '>=', $today)->count(),
            'open_tasks' => Task::query()->where('organization_id', $id)->where('status', '!=', TaskStatus::Completed->value)->count(),
            'documents' => Document::query()->where('organization_id', $id)->whereNull('archived_at')->count(),
            'invitations_sent' => (int) $invitations->sum(),
            'invitations_accepted' => (int) ($invitations[ChamberInvitationStatus::Accepted->value] ?? 0),
            'invitations_rejected' => (int) ($invitations[ChamberInvitationStatus::Rejected->value] ?? 0),
            'invitations_expired' => (int) ($invitations[ChamberInvitationStatus::Expired->value] ?? 0),
            'invitations_cancelled' => (int) ($invitations[ChamberInvitationStatus::Cancelled->value] ?? 0),
            'last_activity_at' => ChamberActivity::query()->where('organization_id', $id)->max('created_at'),
            'refreshed_at' => now(),
        ]);
    }

    /** Rebuilds every chamber's row; returns the number of chambers. */
    public function refreshAll(): int
    {
        $count = 0;
        Organization::query()->where('type', OrganizationType::Chamber->value)->each(function (Organization $organization) use (&$count) {
            $this->refresh($organization);
            $count++;
        });

        return $count;
    }
}
