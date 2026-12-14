<?php

namespace App\Services\Chambers;

use App\Enums\ChamberInvitationStatus;
use App\Enums\HearingStatus;
use App\Enums\MembershipRole;
use App\Enums\TaskStatus;
use App\Models\ChamberActivity;
use App\Models\Client;
use App\Models\Document;
use App\Models\Hearing;
use App\Models\LegalCase;
use App\Models\Task;
use App\Models\User;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Chamber dashboard (Phase 08): chamber totals and member-wise workload,
 * computed live from the practice tables of this chamber only (counts, no
 * record contents). Needs chamber.statistics (checked by the controller).
 */
class ChamberDashboard
{
    public function __construct(private readonly PracticeAccess $practice) {}

    /** @return array{totals: array<string, int>, members: array<int, array<string, mixed>>, generated_at: string} */
    public function build(PracticeContext $context): array
    {
        $org = $context->organization;
        $id = $org->id;
        $today = $this->practice->today($context);
        $weekEnd = Carbon::parse($today)->addDays(7)->toDateString();

        $members = $org->activeMembers()->orderBy('users.name')->get();
        $roles = $members->countBy(fn (User $u) => $u->pivot->role);

        $totals = [
            'members' => $members->count(),
            'senior_advocates' => (int) ($roles[MembershipRole::SeniorAdvocate->value] ?? 0),
            'advocates' => (int) ($roles[MembershipRole::Advocate->value] ?? 0),
            'junior_advocates' => (int) ($roles[MembershipRole::JuniorAdvocate->value] ?? 0),
            'staff' => (int) ($roles[MembershipRole::Staff->value] ?? 0),
            'pending_invitations' => $org->chamberInvitations()->where('status', ChamberInvitationStatus::Pending->value)->where('expires_at', '>', now())->count(),
            'clients' => Client::query()->where('organization_id', $id)->whereNull('archived_at')->count(),
            'cases' => LegalCase::query()->where('organization_id', $id)->whereNull('archived_at')->count(),
            'active_cases' => LegalCase::query()->where('organization_id', $id)->whereNull('archived_at')->where('status', 'active')->count(),
            'hearings_this_week' => $this->scheduled($id)->whereDate('hearing_date', '>=', $today)->whereDate('hearing_date', '<=', $weekEnd)->count(),
            'overdue_hearings' => $this->scheduled($id)->whereDate('hearing_date', '<', $today)->count(),
            'open_tasks' => $this->openTasks($id)->count(),
            'overdue_tasks' => $this->openTasks($id)->whereDate('due_date', '<', $today)->count(),
            'documents' => Document::query()->where('organization_id', $id)->whereNull('archived_at')->count(),
        ];

        return [
            'totals' => $totals,
            'members' => $this->workload($context, $members->all()),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Workload rows, busiest first when $limit is given (dashboard widget), else by name.
     *
     * @param  array<int, User>|null  $members
     * @return array<int, array<string, mixed>>
     */
    public function workload(PracticeContext $context, ?array $members = null, ?int $limit = null): array
    {
        $org = $context->organization;
        $id = $org->id;
        $today = $this->practice->today($context);
        $weekEnd = Carbon::parse($today)->addDays(7)->toDateString();
        $members ??= $org->activeMembers()->orderBy('users.name')->get()->all();

        $rows = array_map(function (User $user) use ($id, $today, $weekEnd) {
            $caseIds = fn ($q) => $q->select('cases.id')->from('cases')
                ->where('cases.organization_id', $id)
                ->whereNull('cases.archived_at')
                ->where(fn ($w) => $w->where('cases.advocate_id', $user->id)
                    ->orWhereIn('cases.id', fn ($m) => $m->select('case_id')->from('case_members')->where('user_id', $user->id)));
            $hearings = fn () => $this->scheduled($id)->where(fn ($w) => $w->where('assigned_to', $user->id)->orWhereIn('case_id', $caseIds));
            $tasks = fn () => $this->openTasks($id)->where('assigned_to', $user->id);

            $last = collect([
                ChamberActivity::query()->where('organization_id', $id)->where('actor_id', $user->id)->max('created_at'),
                DB::table('case_activities')->join('cases', 'cases.id', '=', 'case_activities.case_id')
                    ->where('cases.organization_id', $id)->where('case_activities.actor_id', $user->id)->max('case_activities.created_at'),
                DB::table('document_activities')->join('cases', 'cases.id', '=', 'document_activities.case_id')
                    ->where('cases.organization_id', $id)->where('document_activities.actor_id', $user->id)->max('document_activities.created_at'),
            ])->filter()->map(fn ($v) => Carbon::parse($v))->max();

            return [
                'user' => ['uuid' => $user->uuid, 'name' => $user->name],
                'role' => $user->pivot->role,
                'active_cases' => DB::table('cases')->whereIn('id', $caseIds)->count(),
                'hearings_next_7_days' => $hearings()->whereDate('hearing_date', '>=', $today)->whereDate('hearing_date', '<=', $weekEnd)->count(),
                'overdue_hearings' => $hearings()->whereDate('hearing_date', '<', $today)->count(),
                'open_tasks' => $tasks()->count(),
                'overdue_tasks' => $tasks()->whereDate('due_date', '<', $today)->count(),
                'documents_30_days' => Document::query()->where('organization_id', $id)->where('uploaded_by', $user->id)->where('created_at', '>=', now()->subDays(30))->count(),
                'last_activity_at' => $last?->toIso8601String(),
            ];
        }, $members);

        if ($limit !== null) {
            usort($rows, fn ($a, $b) => [$b['open_tasks'] + $b['hearings_next_7_days'] + $b['overdue_tasks'], $b['active_cases']]
                <=> [$a['open_tasks'] + $a['hearings_next_7_days'] + $a['overdue_tasks'], $a['active_cases']]);
            $rows = array_slice($rows, 0, $limit);
        }

        return $rows;
    }

    private function scheduled(int $organizationId)
    {
        return Hearing::query()->where('organization_id', $organizationId)->where('status', HearingStatus::Scheduled->value);
    }

    private function openTasks(int $organizationId)
    {
        return Task::query()->where('organization_id', $organizationId)->where('status', '!=', TaskStatus::Completed->value);
    }
}
