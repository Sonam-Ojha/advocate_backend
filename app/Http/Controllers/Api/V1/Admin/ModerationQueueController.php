<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\AppealStatus;
use App\Enums\AppealSubject;
use App\Enums\ReportPriority;
use App\Enums\ReportStatus;
use App\Http\Controllers\Controller;
use App\Models\CommunityComment;
use App\Models\CommunityPost;
use App\Models\ContentReport;
use App\Models\ModerationAppeal;
use App\Models\User;
use App\Services\Moderation\Appeals;
use App\Services\Moderation\ModerationQueue;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Phase 16 moderation additions (web only, `admin:moderation.*`): report priority and assignment, the list of
 * moderators, moderator activity, and appeals. Account-level data only; an appeal shows the decision it is about and,
 * for removed content, the report's own snapshot — never a private conversation.
 */
class ModerationQueueController extends Controller
{
    public function __construct(
        private readonly ModerationQueue $queue,
        private readonly Appeals $appeals,
    ) {}

    /** PATCH admin/moderation/reports/{report}/priority {priority, reason?} */
    public function priority(Request $request, string $report): JsonResponse
    {
        $data = $request->validate([
            'priority' => ['required', Rule::in(ReportPriority::values())],
            'reason' => ['nullable', 'string', 'min:3', 'max:1000'],
        ]);
        $model = ContentReport::query()->where('uuid', $report)->where('status', ReportStatus::Open->value)->with('assignee')->firstOrFail();
        $this->queue->setPriority($request->user(), $model, ReportPriority::from($data['priority']), $data['reason'] ?? null);

        return ApiResponse::success($this->queueState($model), __('admin_moderation.priority_saved'));
    }

    /** POST admin/moderation/reports/{report}/assign {moderator: uuid|null} */
    public function assign(Request $request, string $report): JsonResponse
    {
        $data = $request->validate(['moderator' => ['present', 'nullable', 'uuid']]);
        $model = ContentReport::query()->where('uuid', $report)->where('status', ReportStatus::Open->value)->with('assignee')->firstOrFail();
        $moderator = $data['moderator'] !== null ? User::query()->where('uuid', $data['moderator'])->first() : null;
        if ($data['moderator'] !== null && $moderator === null) {
            return ApiResponse::error(__('admin_moderation.errors.not_a_moderator'), 'not_a_moderator', 422);
        }
        $this->queue->assign($request->user(), $model, $moderator);

        return ApiResponse::success($this->queueState($model), $moderator === null ? __('admin_moderation.unassigned') : __('admin_moderation.assigned'));
    }

    /** GET admin/moderation/moderators — who reports can be assigned to. */
    public function moderators(): JsonResponse
    {
        $open = ContentReport::query()->where('status', ReportStatus::Open->value)->whereNotNull('assigned_to')
            ->selectRaw('assigned_to, COUNT(*) AS total')->groupBy('assigned_to')->toBase()->pluck('total', 'assigned_to');

        return ApiResponse::success(['items' => $this->queue->moderators()->map(fn (User $u) => [
            'uuid' => $u->uuid, 'name' => $u->name, 'open_assigned' => (int) ($open[$u->id] ?? 0),
        ])->values()]);
    }

    /** GET admin/moderation/activity?from=&to= — actions per moderator (platform timezone, default the last 30 days). */
    public function activity(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $tz = (string) config('legalworkspace.admin.timezone', 'Asia/Kolkata');
        $to = $data['to'] ?? now($tz)->toDateString();
        $from = $data['from'] ?? Carbon::parse($to, $tz)->subDays(29)->toDateString();
        $max = max(1, (int) config('legalworkspace.community_admin.activity_max_days', 366));
        if (Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1 > $max || $from > $to) {
            return ApiResponse::error(__('admin_moderation.errors.range_too_long', ['days' => $max]), 'range_too_long', 422);
        }

        return ApiResponse::success($this->queue->activity($from, $to));
    }

    /** GET admin/moderation/appeals?status=&subject=&page= (default: pending, oldest first) */
    public function appeals(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(AppealStatus::values())],
            'subject' => ['nullable', Rule::in(AppealSubject::values())],
        ]);
        $status = $data['status'] ?? AppealStatus::Pending->value;
        $page = ModerationAppeal::query()->with(['appellant.roles', 'decider', 'restriction', 'action'])
            ->where('status', $status)
            ->when($data['subject'] ?? null, fn (Builder $q, $s) => $q->where('subject_type', $s))
            ->orderBy('id', $status === AppealStatus::Pending->value ? 'asc' : 'desc')
            ->paginate(Paginated::perPage($request));
        $counts = ModerationAppeal::query()->selectRaw('status, COUNT(*) AS total')->groupBy('status')->toBase()->pluck('total', 'status')
            ->map(fn ($n) => (int) $n)->all();

        return ApiResponse::success([
            ...Paginated::make($page, fn (ModerationAppeal $a) => $this->appeal($a)),
            'counts' => $counts,
        ]);
    }

    /** GET admin/moderation/appeals/{appeal} */
    public function showAppeal(string $appeal): JsonResponse
    {
        $model = ModerationAppeal::query()->where('uuid', $appeal)->with(['appellant.roles', 'decider', 'restriction.creator', 'action.moderator', 'action.report'])->firstOrFail();

        return ApiResponse::success($this->appeal($model, detail: true) + [
            'earlier_appeals' => ModerationAppeal::query()->where('appellant_id', $model->appellant_id)->whereKeyNot($model->id)->count(),
        ]);
    }

    /** POST admin/moderation/appeals/{appeal}/decide {decision: upheld|overturned, reason} */
    public function decide(Request $request, string $appeal): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in([AppealStatus::Upheld->value, AppealStatus::Overturned->value])],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);
        $model = ModerationAppeal::query()->where('uuid', $appeal)->with(['appellant', 'restriction', 'action'])->firstOrFail();
        $decided = $this->appeals->decide($request->user(), $model, AppealStatus::from($data['decision']), $data['reason']);

        return ApiResponse::success($this->appeal($decided->load(['appellant.roles', 'decider', 'restriction', 'action'])), __('admin_moderation.appeal_decided'));
    }

    /** @return array<string, mixed> */
    private function queueState(ContentReport $r): array
    {
        return [
            'uuid' => $r->uuid,
            'priority' => $r->effectivePriority()->value,
            'priority_source' => $r->priority !== null ? 'moderator' : 'reason',
            'assigned_to' => $r->assignee === null ? null : ['uuid' => $r->assignee->uuid, 'name' => $r->assignee->name],
            'assigned_at' => $r->assigned_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function appeal(ModerationAppeal $a, bool $detail = false): array
    {
        $subject = $a->subject_type === AppealSubject::Restriction
            ? ($a->restriction === null ? null : [
                'uuid' => $a->restriction->uuid, 'kind' => $a->restriction->kind->value, 'reason' => $a->restriction->reason,
                'active' => $a->restriction->isActive(), 'starts_at' => $a->restriction->starts_at?->toIso8601String(),
                'ends_at' => $a->restriction->ends_at?->toIso8601String(), 'lifted_at' => $a->restriction->lifted_at?->toIso8601String(),
                ...($detail ? ['restricted_by' => $a->restriction->creator?->name] : []),
            ])
            : ($a->action === null ? null : [
                'uuid' => $a->action->uuid, 'action' => $a->action->action->value, 'content_type' => $a->action->subject_type,
                'content' => $a->action->subject_uuid, 'reason' => $a->action->reason, 'created_at' => $a->action->created_at?->toIso8601String(),
                ...($detail ? [
                    'moderator' => $a->action->moderator?->name,
                    'content_state' => $this->contentState($a->action->subject_type, $a->action->subject_uuid),
                    // What was reported, as the reporter's snapshot (Phase 14); never the conversation or anything around it.
                    'report' => $a->action->report === null ? null : [
                        'uuid' => $a->action->report->uuid, 'reason' => $a->action->report->reason->value, 'snapshot' => $a->action->report->snapshot,
                    ],
                ] : []),
            ]);

        return [
            'uuid' => $a->uuid,
            'status' => $a->status->value,
            'subject_type' => $a->subject_type->value,
            'subject' => $subject,
            'statement' => $a->statement,
            'appellant' => $a->appellant === null ? null : ['uuid' => $a->appellant->uuid, 'name' => $a->appellant->name, 'role' => $a->appellant->getRoleNames()->first()],
            'decided_by' => $a->decider === null ? null : ['uuid' => $a->decider->uuid, 'name' => $a->decider->name],
            'decided_at' => $a->decided_at?->toIso8601String(),
            'decision_reason' => $a->decision_reason,
            'withdrawn_at' => $a->withdrawn_at?->toIso8601String(),
            'created_at' => $a->created_at?->toIso8601String(),
        ];
    }

    private function contentState(?string $type, ?string $uuid): ?string
    {
        return match ($type) {
            'post' => CommunityPost::query()->where('uuid', $uuid)->whereNull('deleted_at')->value('status'),
            'comment' => CommunityComment::query()->where('uuid', $uuid)->whereNull('deleted_at')->value('status'),
            default => null,
        };
    }
}
