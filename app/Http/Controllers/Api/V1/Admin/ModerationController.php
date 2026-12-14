<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ReportPriority;
use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use App\Enums\ReportSubject;
use App\Enums\RestrictionKind;
use App\Http\Controllers\Controller;
use App\Models\CommunityCategory;
use App\Models\CommunityComment;
use App\Models\CommunityPost;
use App\Models\ContentReport;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ModerationAction;
use App\Models\User;
use App\Models\UserRestriction;
use App\Services\Moderation\Moderation;
use App\Services\Moderation\ModerationQueue;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Super Admin moderation (Phase 14, web only; `permission:admin.community.moderate`). Reports carry
 * a snapshot of what was reported; moderators act on public community content, on groups (close /
 * reopen, never their messages) and on accounts. There is no endpoint that opens a private
 * conversation. Every action is recorded in `moderation_actions`.
 */
class ModerationController extends Controller
{
    public function __construct(
        private readonly Moderation $moderation,
        private readonly ModerationQueue $queue,
    ) {}

    public function overview(): JsonResponse
    {
        $open = ContentReport::query()->where('status', ReportStatus::Open->value);

        return ApiResponse::success([
            'open_reports' => (clone $open)->count(),
            'open_by_type' => (clone $open)->selectRaw('subject_type, COUNT(*) as total')->groupBy('subject_type')->pluck('total', 'subject_type'),
            'actions_last_7_days' => ModerationAction::query()->where('created_at', '>=', now()->subDays(7))->count(),
            'active_restrictions' => UserRestriction::query()->whereNull('lifted_at')
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->count(),
            'removed_posts' => CommunityPost::query()->where('status', 'removed')->count(),
            'published_posts' => CommunityPost::query()->where('status', 'published')->whereNull('deleted_at')->count(),
            'closed_groups' => Conversation::query()->where('type', 'group')->where('status', 'closed')->count(),
        ]);
    }

    public function reports(Request $request): JsonResponse
    {
        // Phase 16: priority / assignee filters, sorting and counts for the filter chips.
        $data = $request->validate([
            'status' => ['nullable', Rule::in(ReportStatus::values())],
            'type' => ['nullable', Rule::in(ReportSubject::values())],
            'reason' => ['nullable', Rule::in(ReportReason::values())],
            'priority' => ['nullable', Rule::in(ReportPriority::values())],
            'assignee' => ['nullable', 'string', function (string $attribute, mixed $value, \Closure $fail) {
                if (! in_array($value, ['me', 'unassigned'], true) && ! Str::isUuid((string) $value)) {
                    $fail(__('validation.in', ['attribute' => $attribute]));
                }
            }],
            'sort' => ['nullable', Rule::in(['newest', 'priority'])],
        ]);
        $me = $request->user();
        $query = $this->queue->query($data, $me)->with(['reporter', 'subjectUser', 'handler', 'assignee']);
        $page = $this->queue->sort($query, $data['sort'] ?? 'newest')->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (ContentReport $r) => $this->report($r)),
            'counts' => $this->queue->counts($data, $me),
        ]);
    }

    public function showReport(string $report): JsonResponse
    {
        $model = ContentReport::query()->where('uuid', $report)->with(['reporter', 'subjectUser', 'handler', 'assignee'])->firstOrFail();
        $others = ContentReport::query()->where('subject_type', $model->subject_type->value)->where('subject_id', $model->subject_id)
            ->whereKeyNot($model->id)->count();

        return ApiResponse::success($this->report($model) + [
            'other_reports' => $others,
            'subject_state' => $this->subjectState($model),
            'author_record' => $model->subjectUser !== null ? $this->record($model->subjectUser) : null,
        ]);
    }

    public function act(Request $request, string $report): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['dismiss', 'remove_content', 'warn', 'restrict', 'suspend'])],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'kind' => ['nullable', Rule::in([RestrictionKind::Community->value, RestrictionKind::Messaging->value])],
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);
        $model = ContentReport::query()->where('uuid', $report)->where('status', ReportStatus::Open->value)->firstOrFail();
        $this->moderation->act($request->user(), $model, $data);

        return ApiResponse::success($this->report($model->refresh()->load(['reporter', 'subjectUser', 'handler', 'assignee'])));
    }

    public function posts(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(['published', 'removed'])], 'q' => ['nullable', 'string', 'max:100']]);
        $page = CommunityPost::query()->whereNull('deleted_at')->with(['author', 'category'])
            ->where('status', $data['status'] ?? 'published')
            ->when($data['q'] ?? null, fn ($q, $term) => $q->whereRaw('LOWER(title) LIKE ?', ['%'.addcslashes(mb_strtolower($term), '%_\\').'%']))
            ->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (CommunityPost $p) => [
            'uuid' => $p->uuid, 'title' => $p->title, 'body' => mb_strimwidth($p->body, 0, 600, '…'), 'kind' => $p->kind->value,
            'category' => $p->category?->name_en, 'status' => $p->status, 'removed_reason' => $p->removed_reason,
            'author' => $this->person($p->author), 'like_count' => $p->like_count, 'comment_count' => $p->comment_count,
            'created_at' => $p->created_at?->toIso8601String(),
        ]));
    }

    public function setPost(Request $request, string $post): JsonResponse
    {
        $data = $request->validate(['removed' => ['required', 'boolean'], 'reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $model = CommunityPost::query()->where('uuid', $post)->whereNull('deleted_at')->firstOrFail();
        $data['removed'] ? $this->moderation->removePost($request->user(), $model, $data['reason']) : $this->moderation->restorePost($request->user(), $model, $data['reason']);

        return ApiResponse::success(['status' => $model->refresh()->status]);
    }

    public function setComment(Request $request, string $comment): JsonResponse
    {
        $data = $request->validate(['removed' => ['required', 'boolean'], 'reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $model = CommunityComment::query()->where('uuid', $comment)->whereNull('deleted_at')->firstOrFail();
        $data['removed'] ? $this->moderation->removeComment($request->user(), $model, $data['reason']) : $this->moderation->restoreComment($request->user(), $model, $data['reason']);

        return ApiResponse::success(['status' => $model->refresh()->status]);
    }

    public function setGroup(Request $request, string $group): JsonResponse
    {
        $data = $request->validate(['closed' => ['required', 'boolean'], 'reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $model = Conversation::query()->where('uuid', $group)->where('type', 'group')->firstOrFail();
        $this->moderation->setGroupClosed($request->user(), $model, (bool) $data['closed'], $data['reason']);

        return ApiResponse::success(['status' => $model->refresh()->status]);
    }

    public function user(string $user): JsonResponse
    {
        return ApiResponse::success($this->record(User::query()->where('uuid', $user)->firstOrFail()));
    }

    public function userAction(Request $request, string $user): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['warn', 'restrict', 'suspend'])],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'kind' => ['nullable', Rule::in([RestrictionKind::Community->value, RestrictionKind::Messaging->value])],
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);
        $target = User::query()->where('uuid', $user)->firstOrFail();
        $me = $request->user();
        match ($data['action']) {
            'warn' => $this->moderation->warn($me, $target, $data['reason']),
            'restrict' => $this->moderation->restrict($me, $target, RestrictionKind::from($data['kind'] ?? 'community'), $data['days'] ?? null, $data['reason']),
            'suspend' => $this->moderation->suspend($me, $target, $data['days'] ?? null, $data['reason']),
        };

        return ApiResponse::success($this->record($target->refresh()));
    }

    public function lift(Request $request, string $restriction): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $model = UserRestriction::query()->where('uuid', $restriction)->firstOrFail();
        $this->moderation->lift($request->user(), $model, $data['reason']);

        return ApiResponse::success($this->record($model->user->refresh()));
    }

    public function history(Request $request): JsonResponse
    {
        $data = $request->validate(['user' => ['nullable', 'uuid']]);
        $page = ModerationAction::query()->with(['moderator', 'targetUser'])
            ->when($data['user'] ?? null, fn ($q, $u) => $q->whereIn('target_user_id', User::query()->select('id')->where('uuid', $u)))
            ->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (ModerationAction $a) => $this->action($a)));
    }

    public function guidelines(): JsonResponse
    {
        $g = $this->moderation->guidelines();

        return ApiResponse::success(['guidelines_en' => $g->guidelines_en, 'guidelines_hi' => $g->guidelines_hi,
            'version' => (int) $g->guidelines_version, 'updated_at' => $g->updated_at?->toIso8601String()]);
    }

    public function updateGuidelines(Request $request): JsonResponse
    {
        $data = $request->validate(['guidelines_en' => ['nullable', 'string', 'max:20000'], 'guidelines_hi' => ['nullable', 'string', 'max:20000']]);
        $this->moderation->updateGuidelines($request->user(), $data['guidelines_en'] ?? null, $data['guidelines_hi'] ?? null);

        return $this->guidelines();
    }

    public function categories(): JsonResponse
    {
        return ApiResponse::success(['items' => CommunityCategory::query()->orderBy('position')->get()->map(fn (CommunityCategory $c) => [
            'uuid' => $c->uuid, 'slug' => $c->slug, 'name_en' => $c->name_en, 'name_hi' => $c->name_hi,
            'position' => $c->position, 'is_active' => $c->is_active,
            'posts' => CommunityPost::query()->where('category_id', $c->id)->whereNull('deleted_at')->count(),
        ])->values()]);
    }

    public function saveCategory(Request $request, ?string $category = null): JsonResponse
    {
        $required = $category === null ? 'required' : 'sometimes';
        $data = $request->validate([
            'name_en' => [$required, 'string', 'min:2', 'max:60'],
            'name_hi' => [$required, 'string', 'min:2', 'max:60'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $model = $category !== null ? CommunityCategory::query()->where('uuid', $category)->firstOrFail() : null;
        $this->moderation->saveCategory($request->user(), $model, $data);

        return $this->categories();
    }

    /** @return array<string, mixed> */
    private function report(ContentReport $r): array
    {
        return [
            'uuid' => $r->uuid, 'type' => $r->subject_type->value, 'subject' => $r->subject_uuid,
            'reason' => $r->reason->value, 'details' => $r->details, 'snapshot' => $r->snapshot,
            'status' => $r->status->value, 'resolution' => $r->resolution,
            'reporter' => $this->person($r->reporter), 'subject_user' => $this->person($r->subjectUser),
            'handled_by' => $r->handler?->name, 'handled_at' => $r->handled_at?->toIso8601String(),
            'created_at' => $r->created_at?->toIso8601String(),
            // Phase 16: priority (set by a moderator, else derived from the reason) and assignment.
            'priority' => $r->effectivePriority()->value,
            'priority_source' => $r->priority !== null ? 'moderator' : 'reason',
            'assigned_to' => $r->assignee === null ? null : ['uuid' => $r->assignee->uuid, 'name' => $r->assignee->name],
            'assigned_at' => $r->assigned_at?->toIso8601String(),
        ];
    }

    private function subjectState(ContentReport $r): ?string
    {
        return match ($r->subject_type) {
            ReportSubject::Post => CommunityPost::query()->whereKey($r->subject_id)->value('status'),
            ReportSubject::Comment => CommunityComment::query()->whereKey($r->subject_id)->value('status'),
            ReportSubject::Group => Conversation::query()->whereKey($r->subject_id)->value('status'),
            ReportSubject::Message => Message::query()->whereKey($r->subject_id)->value('deleted_at') !== null ? 'removed' : 'published',
            ReportSubject::User => User::query()->whereKey($r->subject_id)->value('status'),
        };
    }

    /** @return array<string, mixed> account-level data only: no phone, email or practice data */
    private function record(User $user): array
    {
        return $this->person($user) + [
            'status' => $user->status->value,
            'restrictions' => UserRestriction::query()->where('user_id', $user->id)->orderByDesc('id')->limit(50)->get()->map(fn (UserRestriction $x) => [
                'uuid' => $x->uuid, 'kind' => $x->kind->value, 'reason' => $x->reason, 'active' => $x->isActive(),
                'starts_at' => $x->starts_at?->toIso8601String(), 'ends_at' => $x->ends_at?->toIso8601String(),
                'lifted_at' => $x->lifted_at?->toIso8601String(),
            ])->values(),
            'reports_against' => ContentReport::query()->where('subject_user_id', $user->id)->count(),
            'warnings' => ModerationAction::query()->where('target_user_id', $user->id)->where('action', 'warn')->count(),
            'history' => ModerationAction::query()->where('target_user_id', $user->id)->with(['moderator', 'targetUser'])->orderByDesc('id')->limit(50)->get()
                ->map(fn (ModerationAction $a) => $this->action($a))->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function action(ModerationAction $a): array
    {
        return [
            'uuid' => $a->uuid, 'action' => $a->action->value, 'subject_type' => $a->subject_type, 'subject' => $a->subject_uuid,
            'reason' => $a->reason, 'properties' => $a->properties, 'moderator' => $a->moderator?->name,
            'target' => $this->person($a->targetUser), 'created_at' => $a->created_at?->toIso8601String(),
        ];
    }

    /** @return array{uuid: string, name: string, role: ?string}|null */
    private function person(?User $user): ?array
    {
        return $user === null ? null : ['uuid' => $user->uuid, 'name' => $user->name, 'role' => $user->getRoleNames()->first()];
    }
}
