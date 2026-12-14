<?php

namespace App\Services\Moderation;

use App\Enums\AdminPermission;
use App\Enums\AdminStatus;
use App\Enums\ModerationActionType;
use App\Enums\ReportPriority;
use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use App\Models\ContentReport;
use App\Models\ModerationAction;
use App\Models\PlatformAdmin;
use App\Models\User;
use App\Services\Admin\AdminAccess;
use App\Services\Admin\AdminAudit;
use App\Support\Api\ApiAbort;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phase 16 additions to the moderation queue (Phase 14 reports): priority (derived from the reason until a moderator
 * sets it), assignment to a moderator (an active admin holding `moderation.edit`), queue filters with counts, and the
 * per-moderator activity report from `moderation_actions`. Reports keep their own snapshot; nothing here opens a private
 * conversation.
 */
class ModerationQueue
{
    public function __construct(
        private readonly AdminAccess $access,
        private readonly AdminAudit $audit,
    ) {}

    /** SQL of a report's effective priority: the moderator's value, else the one derived from the reason (portable SQL). */
    public static function priorityExpression(): string
    {
        $cases = '';
        foreach (ReportReason::cases() as $reason) {
            $cases .= " WHEN '{$reason->value}' THEN '".ReportPriority::forReason($reason)->value."'";
        }

        return "COALESCE(content_reports.priority, CASE content_reports.reason{$cases} ELSE 'normal' END)";
    }

    private static function rankExpression(): string
    {
        $cases = '';
        foreach (ReportPriority::cases() as $priority) {
            $cases .= " WHEN '{$priority->value}' THEN {$priority->rank()}";
        }

        return 'CASE '.self::priorityExpression().$cases.' ELSE 0 END';
    }

    /**
     * Reports matching the filters: status (default open), type, reason, priority, assignee (`me` | `unassigned` | a uuid).
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<ContentReport>
     */
    public function query(array $filters, User $me, bool $withStatus = true, bool $withAssignee = true): Builder
    {
        return ContentReport::query()
            ->when($withStatus, fn (Builder $q) => $q->where('content_reports.status', $filters['status'] ?? ReportStatus::Open->value))
            ->when($filters['type'] ?? null, fn (Builder $q, $t) => $q->where('content_reports.subject_type', $t))
            ->when($filters['reason'] ?? null, fn (Builder $q, $r) => $q->where('content_reports.reason', $r))
            ->when($filters['priority'] ?? null, fn (Builder $q, $p) => $q->whereRaw(self::priorityExpression().' = ?', [$p]))
            ->when($withAssignee ? ($filters['assignee'] ?? null) : null, function (Builder $q, string $assignee) use ($me) {
                match ($assignee) {
                    'me' => $q->where('content_reports.assigned_to', $me->id),
                    'unassigned' => $q->whereNull('content_reports.assigned_to'),
                    default => $q->whereIn('content_reports.assigned_to', User::query()->select('id')->where('uuid', $assignee)),
                };
            });
    }

    /** @param Builder<ContentReport> $query */
    public function sort(Builder $query, string $sort): Builder
    {
        return $sort === 'priority'
            ? $query->orderByRaw(self::rankExpression().' DESC')->orderBy('content_reports.id')
            : $query->orderByDesc('content_reports.id');
    }

    /**
     * Counts for the queue's filter chips: by status, reason, priority and type within the other filters, plus mine /
     * unassigned (for the selected status).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function counts(array $filters, User $me): array
    {
        $status = $filters['status'] ?? ReportStatus::Open->value;
        $group = function (string $expression, string $exclude) use ($filters, $me): array {
            $rest = $filters;
            unset($rest[$exclude]);

            return $this->query($rest, $me)->selectRaw("{$expression} AS bucket, COUNT(*) AS total")
                ->groupByRaw($expression)->toBase()->pluck('total', 'bucket')->map(fn ($n) => (int) $n)->all();
        };
        $statusRest = $filters;
        unset($statusRest['status']);

        return [
            'status' => $this->query($statusRest, $me, withStatus: false)->selectRaw('content_reports.status AS bucket, COUNT(*) AS total')
                ->groupBy('content_reports.status')->toBase()->pluck('total', 'bucket')->map(fn ($n) => (int) $n)->all(),
            'reason' => $group('content_reports.reason', 'reason'),
            'priority' => $group(self::priorityExpression(), 'priority'),
            'type' => $group('content_reports.subject_type', 'type'),
            'assigned_to_me' => $this->query([...$filters, 'status' => $status], $me, withAssignee: false)->where('content_reports.assigned_to', $me->id)->count(),
            'unassigned' => $this->query([...$filters, 'status' => $status], $me, withAssignee: false)->whereNull('content_reports.assigned_to')->count(),
        ];
    }

    public function setPriority(User $by, ContentReport $report, ReportPriority $priority, ?string $reason): ContentReport
    {
        $before = $report->effectivePriority()->value;
        $report->forceFill(['priority' => $priority])->save();
        $this->audit->record('moderation.report.priority', 'moderation', ['type' => 'report', 'uuid' => $report->uuid],
            ['priority' => $before], ['priority' => $priority->value], $reason);

        return $report;
    }

    /** Assigns an open report to a moderator (or clears the assignment with null). */
    public function assign(User $by, ContentReport $report, ?User $moderator): ContentReport
    {
        if ($moderator !== null && ! $this->eligible($moderator)) {
            ApiAbort::with(__('admin_moderation.errors.not_a_moderator'), 'not_a_moderator', 422);
        }
        $before = $report->assignee?->uuid;
        $report->forceFill(['assigned_to' => $moderator?->id, 'assigned_at' => $moderator !== null ? now() : null])->save();
        $this->audit->record('moderation.report.assigned', 'moderation', ['type' => 'report', 'uuid' => $report->uuid],
            ['assigned_to' => $before], ['assigned_to' => $moderator?->uuid]);

        return $report->setRelation('assignee', $moderator);
    }

    /** An active admin who may act on reports. */
    public function eligible(User $user): bool
    {
        $this->access->forget($user);

        return $this->access->can($user, AdminPermission::ModerationEdit);
    }

    /** @return Collection<int, User> active admins holding `moderation.edit` (the owner included) */
    public function moderators(): Collection
    {
        return PlatformAdmin::query()->with(['role', 'user'])->where('status', AdminStatus::Active->value)->get()
            ->filter(fn (PlatformAdmin $a) => $a->user !== null
                && ($a->isOwner() || in_array(AdminPermission::ModerationEdit->value, $a->role?->permissionList() ?? [], true)))
            ->map(fn (PlatformAdmin $a) => $a->user)
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    /**
     * Actions per moderator over a date range (platform timezone, inclusive), from `moderation_actions`.
     *
     * @return array<string, mixed>
     */
    public function activity(string $from, string $to): array
    {
        $tz = (string) config('legalworkspace.admin.timezone', 'Asia/Kolkata');
        $start = Carbon::parse($from, $tz)->startOfDay()->utc();
        $end = Carbon::parse($to, $tz)->endOfDay()->utc();
        $rows = ModerationAction::query()->whereBetween('created_at', [$start, $end])->whereNotNull('moderator_id')
            ->select(['moderator_id', 'action', DB::raw('COUNT(*) AS total'), DB::raw('MAX(created_at) AS last_at')])
            ->groupBy('moderator_id', 'action')->toBase()->get();
        $people = User::query()->whereIn('id', $rows->pluck('moderator_id')->unique()->all())->get(['id', 'uuid', 'name'])->keyBy('id');

        $items = $rows->groupBy('moderator_id')->map(function (Collection $group, int|string $id) use ($people) {
            $user = $people->get((int) $id);
            $byAction = $group->mapWithKeys(fn ($r) => [$r->action => (int) $r->total])->all();
            ksort($byAction);

            return [
                'moderator' => $user === null ? null : ['uuid' => $user->uuid, 'name' => $user->name],
                'total' => array_sum($byAction),
                'by_action' => $byAction,
                'last_action_at' => Carbon::parse((string) $group->max('last_at'))->toIso8601String(),
            ];
        })->sortByDesc('total')->values()->all();

        $totals = [];
        foreach ($rows as $row) {
            $totals[$row->action] = ($totals[$row->action] ?? 0) + (int) $row->total;
        }
        ksort($totals);

        return [
            'from' => $from,
            'to' => $to,
            'timezone' => $tz,
            'actions' => ModerationActionType::values(),
            'totals' => $totals,
            'items' => $items,
        ];
    }
}
