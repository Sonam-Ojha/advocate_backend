<?php

namespace App\Services\Dashboard;

use App\Enums\CaseStatus;
use App\Enums\ChamberPermission;
use App\Enums\DashboardModule;
use App\Enums\HearingStatus;
use App\Enums\OrganizationType;
use App\Enums\Permission;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\AiConversation;
use App\Models\Client;
use App\Models\Document;
use App\Models\Hearing;
use App\Models\LegalCase;
use App\Models\Organization;
use App\Models\Task;
use App\Models\User;
use App\Services\Ai\AiChat;
use App\Services\Chambers\ChamberDashboard;
use App\Services\Chambers\ChamberInvitations;
use App\Services\Documents\DocumentAccess;
use App\Services\Features\FeatureGate;
use App\Services\Hearings\HearingAccess;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use App\Services\Preferences\Preferences;
use App\Services\Tasks\TaskAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Advocate dashboard. Cases, upcoming hearing dates and clients come from
 * the practice tables (Phase 05), scoped exactly like the case and client
 * lists (PracticeAccess). Practice summary, account setup and notifications
 * are real data too. Documents are real data since Phase 06; hearings (from
 * the hearings table) and tasks since Phase 07; chambers (invitations,
 * memberships, workload of the selected chamber) since Phase 08; Legal AI
 * (assistant availability, usage today, recent conversations) since Phase 09.
 * Fees stay "unavailable" until that module exists.
 */
class AdvocateDashboard extends DashboardBuilder
{
    /** Items listed in each dashboard widget. */
    public const LIST_LIMIT = 5;

    /** Days in the "added" trends of cases, clients and documents (2026-12-23 web charts). */
    public const TREND_DAYS = 30;

    /** Days ahead in the hearings calendar chart. */
    public const AHEAD_DAYS = 14;

    public function __construct(
        private readonly PracticeAccess $access,
        private readonly DocumentAccess $documents,
        private readonly HearingAccess $hearingAccess,
        private readonly TaskAccess $tasks,
        private readonly ChamberInvitations $chamberInvitations,
        private readonly ChamberDashboard $chamberDashboard,
        private readonly Preferences $preferences,
    ) {}

    public function build(User $user, Request $request): array
    {
        $user->loadMissing('advocateProfile');
        $context = $this->access->contextOrNull($user);
        $practice = $context?->organization;

        return [
            'user' => ['name' => $user->name],
            'practice' => $practice ? [
                'uuid' => $practice->uuid,
                'name' => $practice->name,
                'type' => $practice->type?->value,
                'role' => $context->role->value,
            ] : null,
            'verification_status' => $user->advocateProfile?->verification_status?->value ?? 'unverified',
            'widgets' => [
                'cases' => $context ? $this->cases($context) : $this->unavailable(DashboardModule::Cases),
                'hearings' => $context ? $this->hearings($context) : $this->unavailable(DashboardModule::Hearings),
                'tasks' => $context ? $this->tasks($context) : $this->unavailable(DashboardModule::Tasks),
                'clients' => $context ? $this->clients($context) : $this->unavailable(DashboardModule::Clients),
                'documents' => $context ? $this->documents($context) : $this->unavailable(DashboardModule::Documents),
                'chambers' => $this->chambers($user, $context),
                'legal_ai' => $this->legalAi($user),
                'messages' => $this->messages($user),
                'notifications' => $this->notifications($user, $request),
                'account_setup' => $this->accountSetup($user, advocate: true),
            ],
            // Phase 15: the advocate's own selection and order (default: the Phase 04–14 list), each with
            // availability from the QuickActions registry (practice, permission, subscription, feature switch).
            'quick_actions' => $this->preferences->quickActions($user, $context),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cases(PracticeContext $context): array
    {
        $counts = $this->access->cases($context)
            ->whereNull('cases.archived_at')
            ->selectRaw('cases.status AS status, COUNT(*) AS aggregate')
            ->groupBy('cases.status')
            ->toBase()
            ->pluck('aggregate', 'status');

        $recent = $this->access->cases($context)
            ->whereNull('cases.archived_at')
            ->with('clients')
            ->orderByDesc('cases.updated_at')
            ->orderByDesc('cases.id')
            ->limit(self::LIST_LIMIT)
            ->get();

        return $this->ready([
            'total' => (int) $counts->sum(),
            'active' => (int) ($counts[CaseStatus::Active->value] ?? 0),
            'pending' => (int) ($counts[CaseStatus::Pending->value] ?? 0),
            'closed' => (int) ($counts[CaseStatus::Closed->value] ?? 0),
            'trend' => $this->addedPerDay($this->access->cases($context)->whereNull('cases.archived_at'), 'cases.created_at', $context),
            'recent' => $recent->map(fn (LegalCase $case) => [
                'uuid' => $case->uuid,
                'title' => $case->title,
                'case_number' => $case->case_number,
                'status' => $case->status?->value,
                'next_hearing_date' => $case->next_hearing_date?->toDateString(),
                'clients' => $case->clients->pluck('name')->values()->all(),
            ])->all(),
        ]);
    }

    /**
     * Hearings (Phase 07): scheduled hearings of the cases the advocate can
     * open (HearingAccess), on active, not-closed cases. Overdue = still
     * scheduled with a date before today (outcome not recorded).
     *
     * @return array<string, mixed>
     */
    private function hearings(PracticeContext $context): array
    {
        $today = $this->access->today($context);
        $weekEnd = Carbon::parse($today)->addDays(7)->toDateString();
        $base = fn () => $this->hearingAccess->hearings($context)
            ->where('hearings.status', HearingStatus::Scheduled->value)
            ->whereHas('legalCase', fn (Builder $c) => $c->whereNull('cases.archived_at')->where('cases.status', '!=', CaseStatus::Closed->value));

        $upcoming = $base()
            ->with('legalCase')
            ->whereDate('hearings.hearing_date', '>=', $today)
            ->orderBy('hearings.hearing_date')
            ->orderByRaw('CASE WHEN hearings.hearing_time IS NULL THEN 1 ELSE 0 END')
            ->orderBy('hearings.hearing_time')
            ->orderBy('hearings.id')
            ->limit(self::LIST_LIMIT)
            ->get();

        // Phase 15 (D11): the three figures in one query. Dates are compared as Y-m-d strings with an
        // exclusive upper bound, which works for SQLite ("Y-m-d 00:00:00") and MySQL DATE columns alike.
        $counts = $base()->toBase()->selectRaw(
            'SUM(CASE WHEN hearings.hearing_date >= ? AND hearings.hearing_date < ? THEN 1 ELSE 0 END) AS today_count, '
            .'SUM(CASE WHEN hearings.hearing_date >= ? AND hearings.hearing_date < ? THEN 1 ELSE 0 END) AS week_count, '
            .'SUM(CASE WHEN hearings.hearing_date < ? THEN 1 ELSE 0 END) AS overdue_count',
            [$today, self::nextDay($today), $today, self::nextDay($weekEnd), $today],
        )->first();

        return $this->ready([
            'today' => (int) ($counts->today_count ?? 0),
            'this_week' => (int) ($counts->week_count ?? 0),
            'overdue' => (int) ($counts->overdue_count ?? 0),
            'ahead' => $this->hearingsAhead($base(), $today),
            'items' => $upcoming->map(fn (Hearing $hearing) => [
                'uuid' => $hearing->legalCase->uuid,
                'hearing_uuid' => $hearing->uuid,
                'title' => $hearing->legalCase->title,
                'case_number' => $hearing->legalCase->case_number,
                'court_name' => $hearing->court_name,
                'courtroom' => $hearing->courtroom,
                'purpose' => $hearing->purpose,
                'date' => $hearing->hearing_date->toDateString(),
                'time' => $hearing->time(),
            ])->all(),
        ]);
    }

    /**
     * Tasks (Phase 07) the advocate can see (TaskAccess): open work by deadline.
     *
     * @return array<string, mixed>
     */
    private function tasks(PracticeContext $context): array
    {
        $today = $this->access->today($context);
        $open = fn () => $this->tasks->tasks($context)->where('tasks.status', '!=', TaskStatus::Completed->value);

        $items = $open()
            ->with('legalCase')
            ->orderByRaw('CASE WHEN tasks.due_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('tasks.due_date')
            ->orderByRaw("CASE tasks.priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END")
            ->orderBy('tasks.id')
            ->limit(self::LIST_LIMIT)
            ->get();

        // Phase 15 (D11): the four figures in one query (see hearings() for the date comparison).
        $counts = $open()->toBase()->selectRaw(
            'COUNT(*) AS open_count, '
            .'SUM(CASE WHEN tasks.due_date >= ? AND tasks.due_date < ? THEN 1 ELSE 0 END) AS today_count, '
            .'SUM(CASE WHEN tasks.due_date < ? THEN 1 ELSE 0 END) AS overdue_count, '
            .'SUM(CASE WHEN tasks.priority IN (?, ?) THEN 1 ELSE 0 END) AS urgent_count, '
            .'SUM(CASE WHEN tasks.due_date IS NULL THEN 1 ELSE 0 END) AS undated_count',
            [$today, self::nextDay($today), $today, TaskPriority::Urgent->value, TaskPriority::High->value],
        )->first();

        return $this->ready([
            'open' => (int) ($counts->open_count ?? 0),
            'due_today' => (int) ($counts->today_count ?? 0),
            'overdue' => (int) ($counts->overdue_count ?? 0),
            'urgent' => (int) ($counts->urgent_count ?? 0),
            'no_due_date' => (int) ($counts->undated_count ?? 0),
            'items' => $items->map(fn (Task $task) => [
                'uuid' => $task->uuid,
                'title' => $task->title,
                'priority' => $task->priority->value,
                'status' => $task->status->value,
                'due_date' => $task->due_date?->toDateString(),
                'due_time' => $task->time(),
                'overdue' => $task->due_date !== null && $task->due_date->toDateString() < $today,
                'case' => $task->legalCase ? ['uuid' => $task->legalCase->uuid, 'title' => $task->legalCase->title] : null,
            ])->all(),
        ]);
    }

    /**
     * Chambers (Phase 08): pending invitations, the chambers the advocate
     * belongs to, and — when the selected practice is a chamber and they hold
     * chamber.statistics — its member and invitation counts and the five
     * busiest members.
     *
     * @return array<string, mixed>
     */
    private function chambers(User $user, ?PracticeContext $context): array
    {
        $invitations = $this->chamberInvitations->forUser($user)
            ->with('organization')
            ->orderBy('expires_at')
            ->limit(self::LIST_LIMIT)
            ->get();
        $memberships = $this->access->activeMemberships($user)
            ->where('organizations.type', OrganizationType::Chamber->value)
            ->orderBy('organizations.name')
            ->get();

        $current = null;
        if ($context !== null && $context->organization->isChamber() && $context->can(ChamberPermission::ViewStatistics)) {
            $chamber = $context->organization;
            $current = [
                'uuid' => $chamber->uuid,
                'name' => $chamber->name,
                'members' => $chamber->activeMembers()->count(),
                'pending_invitations' => $chamber->chamberInvitations()->where('status', 'pending')->where('expires_at', '>', now())->count(),
                'workload' => $this->chamberDashboard->workload($context, null, self::LIST_LIMIT),
            ];
        }

        return $this->ready([
            'invitations' => $invitations->map(fn ($invitation) => [
                'uuid' => $invitation->uuid,
                'chamber' => ['uuid' => $invitation->organization->uuid, 'name' => $invitation->organization->name],
                'role' => $invitation->role->value,
                'expires_at' => $invitation->expires_at->toIso8601String(),
            ])->all(),
            'memberships' => $memberships->map(fn (Organization $org) => [
                'uuid' => $org->uuid,
                'name' => $org->name,
                'role' => $org->pivot->role,
            ])->all(),
            'current' => $current,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function clients(PracticeContext $context): array
    {
        $active = fn () => $this->access->clients($context)->whereNull('clients.archived_at');

        $recent = $active()
            ->with('latestInvitation')
            ->orderByDesc('clients.created_at')
            ->orderByDesc('clients.id')
            ->limit(self::LIST_LIMIT)
            ->get();

        $counts = $active()->toBase()
            ->selectRaw('COUNT(*) AS total_count, SUM(CASE WHEN clients.user_id IS NOT NULL THEN 1 ELSE 0 END) AS portal_count')
            ->first();

        return $this->ready([
            'total' => (int) ($counts->total_count ?? 0),
            'with_portal' => (int) ($counts->portal_count ?? 0),
            'trend' => $this->addedPerDay($active(), 'clients.created_at', $context),
            'recent' => $recent->map(fn (Client $client) => [
                'uuid' => $client->uuid,
                'name' => $client->name,
                'phone' => $client->phone,
                'portal_status' => $client->portalStatus()->value,
            ])->all(),
        ]);
    }

    /**
     * Documents the advocate can open (DocumentAccess scope).
     *
     * @return array<string, mixed>
     */
    private function documents(PracticeContext $context): array
    {
        $active = fn () => $this->documents->documents($context)->whereNull('documents.archived_at');

        $recent = $active()
            ->with(['legalCase', 'currentVersion'])
            ->orderByDesc('documents.created_at')
            ->orderByDesc('documents.id')
            ->limit(self::LIST_LIMIT)
            ->get();

        $counts = $active()->toBase()->selectRaw(
            'COUNT(*) AS total_count, '
            .'SUM(CASE WHEN documents.created_at >= ? THEN 1 ELSE 0 END) AS week_count, '
            .'SUM(CASE WHEN EXISTS (SELECT 1 FROM document_shares WHERE document_shares.document_id = documents.id '
            .'AND document_shares.revoked_at IS NULL) THEN 1 ELSE 0 END) AS shared_count',
            [now()->subDays(7)],
        )->first();

        return $this->ready([
            'total' => (int) ($counts->total_count ?? 0),
            'this_week' => (int) ($counts->week_count ?? 0),
            'shared' => (int) ($counts->shared_count ?? 0),
            'trend' => $this->addedPerDay($active(), 'documents.created_at', $context),
            'recent' => $recent->map(fn (Document $document) => [
                'uuid' => $document->uuid,
                'title' => $document->title,
                'category' => $document->category->value,
                'extension' => $document->currentVersion?->extension,
                'case' => ['uuid' => $document->legalCase->uuid, 'title' => $document->legalCase->title],
                'created_at' => $document->created_at?->toIso8601String(),
            ])->all(),
        ]);
    }

    /**
     * Records added on each of the last TREND_DAYS days of the practice's calendar (oldest first, zero days
     * included), for the dashboard charts. One query: only the timestamps of that window are read.
     *
     * @param  Builder<Model>  $query
     * @return list<array{date: string, value: int}>
     */
    private function addedPerDay(Builder $query, string $column, PracticeContext $context): array
    {
        $timezone = $this->timezone($context);
        $start = now($timezone)->startOfDay()->subDays(self::TREND_DAYS - 1);
        $days = [];
        for ($day = $start->copy(); count($days) < self::TREND_DAYS; $day->addDay()) {
            $days[$day->toDateString()] = 0;
        }

        $query->toBase()->where($column, '>=', $start->copy()->utc())->pluck($column)
            ->each(function ($value) use (&$days, $timezone) {
                $date = Carbon::parse($value, 'UTC')->setTimezone($timezone)->toDateString();
                if (isset($days[$date])) {
                    $days[$date]++;
                }
            });

        return collect($days)->map(fn (int $count, string $date) => ['date' => $date, 'value' => $count])->values()->all();
    }

    /**
     * Scheduled hearings on each of the next AHEAD_DAYS days, today first (zero days included).
     *
     * @param  Builder<Hearing>  $scheduled
     * @return list<array{date: string, value: int}>
     */
    private function hearingsAhead(Builder $scheduled, string $today): array
    {
        $days = [];
        for ($day = Carbon::parse($today); count($days) < self::AHEAD_DAYS; $day->addDay()) {
            $days[$day->toDateString()] = 0;
        }
        $end = Carbon::parse($today)->addDays(self::AHEAD_DAYS)->toDateString();

        $scheduled->toBase()
            ->where('hearings.hearing_date', '>=', $today)
            ->where('hearings.hearing_date', '<', $end)
            ->pluck('hearings.hearing_date')
            ->each(function ($value) use (&$days) {
                $date = substr((string) $value, 0, 10);
                if (isset($days[$date])) {
                    $days[$date]++;
                }
            });

        return collect($days)->map(fn (int $count, string $date) => ['date' => $date, 'value' => $count])->values()->all();
    }

    private function timezone(PracticeContext $context): string
    {
        return $context->organization->timezone ?: (string) config('legalworkspace.practice.default_timezone');
    }

    /** The calendar day after a Y-m-d date (exclusive upper bound of a day range). */
    private static function nextDay(string $date): string
    {
        return Carbon::parse($date)->addDay()->toDateString();
    }

    private function aiEnabled(User $user): bool
    {
        return app(FeatureGate::class)->enabled('ai_assistant', $user) && $user->can(Permission::UseAiAssistant->value);
    }

    /**
     * Legal AI widget (Phase 09): whether the assistant can be used now, today's
     * usage and the three latest conversations (titles only).
     *
     * @return array<string, mixed>
     */
    private function legalAi(User $user): array
    {
        if (! $this->aiEnabled($user)) {
            return $this->unavailable(DashboardModule::LegalAi);
        }

        $status = app(AiChat::class)->status($user);
        $recent = AiConversation::query()->where('user_id', $user->id)
            ->orderByDesc('last_message_at')->orderByDesc('id')->limit(3)->get();

        return $this->ready([
            'available' => $status['available'],
            'reason' => $status['reason'],
            'conversations' => AiConversation::query()->where('user_id', $user->id)->count(),
            'requests_today' => $status['usage']['daily']['requests'],
            'daily_request_limit' => $status['usage']['daily']['request_limit'],
            'recent' => $recent->map(fn (AiConversation $c) => [
                'uuid' => $c->uuid,
                'title' => $c->title,
                'last_message_at' => $c->last_message_at?->toIso8601String(),
            ])->all(),
        ]);
    }
}
