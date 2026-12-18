<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ReportPriority;
use App\Enums\ReportStatus;
use App\Http\Controllers\Controller;
use App\Models\ContentReport;
use App\Models\User;
use App\Services\Moderation\ModerationQueue;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Phase 16 moderation additions (web only, `admin:moderation.*`): report priority and assignment, the list of
 * moderators and moderator activity.
 */
class ModerationQueueController extends Controller
{
    public function __construct(private readonly ModerationQueue $queue) {}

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
}
