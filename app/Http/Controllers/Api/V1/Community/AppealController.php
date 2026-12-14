<?php

namespace App\Http\Controllers\Api\V1\Community;

use App\Enums\AppealSubject;
use App\Http\Controllers\Controller;
use App\Models\CommunityComment;
use App\Models\CommunityPost;
use App\Models\ModerationAction;
use App\Models\ModerationAppeal;
use App\Models\UserRestriction;
use App\Services\Moderation\Appeals;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * An advocate's or client's own moderation appeals (Phase 16): what they can appeal, their appeals, a new appeal and
 * withdrawal. Only their own restriction or the removal of their own post or comment; anything else is 404.
 */
class AppealController extends Controller
{
    public function __construct(private readonly Appeals $appeals) {}

    /** GET appeals — my appeals, newest first. */
    public function index(Request $request): JsonResponse
    {
        $page = ModerationAppeal::query()->where('appellant_id', $request->user()->id)->with(['restriction', 'action'])
            ->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (ModerationAppeal $a) => $this->appeal($a)));
    }

    /** GET appeals/appealable — my active restrictions and removed posts / comments, with any open appeal. */
    public function appealable(Request $request): JsonResponse
    {
        $me = $request->user();
        ['restrictions' => $restrictions, 'actions' => $actions] = $this->appeals->appealable($me);
        $open = ModerationAppeal::query()->where('appellant_id', $me->id)->whereNotNull('open_key')->get(['uuid', 'open_key'])
            ->pluck('uuid', 'open_key');
        $posts = CommunityPost::query()->whereIn('uuid', $actions->where('subject_type', 'post')->pluck('subject_uuid'))->pluck('title', 'uuid');
        $comments = CommunityComment::query()->with('post:id,title')
            ->whereIn('uuid', $actions->where('subject_type', 'comment')->pluck('subject_uuid'))->get()->keyBy('uuid');

        return ApiResponse::success([
            'restrictions' => $restrictions->map(fn (UserRestriction $r) => [
                'uuid' => $r->uuid, 'kind' => $r->kind->value, 'reason' => $r->reason,
                'starts_at' => $r->starts_at?->toIso8601String(), 'ends_at' => $r->ends_at?->toIso8601String(),
                'open_appeal' => $open['restriction:'.$r->id] ?? null,
            ])->values(),
            'removals' => $actions->map(fn (ModerationAction $a) => [
                'uuid' => $a->uuid, 'content_type' => $a->subject_type, 'content' => $a->subject_uuid,
                'title' => $a->subject_type === 'post' ? $posts[$a->subject_uuid] ?? null : $comments->get($a->subject_uuid)?->post?->title,
                'reason' => $a->reason, 'removed_at' => $a->created_at?->toIso8601String(),
                'open_appeal' => $open['content:'.$a->subject_type.':'.$a->subject_uuid] ?? null,
            ])->values(),
        ]);
    }

    /** POST appeals {subject_type: restriction|action, subject: uuid, statement} */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subject_type' => ['required', Rule::in(AppealSubject::values())],
            'subject' => ['required', 'uuid'],
            'statement' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        $appeal = $this->appeals->create($request->user(), AppealSubject::from($data['subject_type']), $data['subject'], $data['statement']);

        return ApiResponse::success($this->appeal($appeal->load(['restriction', 'action'])), __('appeals.created'), 201);
    }

    /** POST appeals/{appeal}/withdraw */
    public function withdraw(Request $request, string $appeal): JsonResponse
    {
        $model = ModerationAppeal::query()->where('uuid', $appeal)->where('appellant_id', $request->user()->id)->firstOrFail();

        return ApiResponse::success($this->appeal($this->appeals->withdraw($request->user(), $model)->load(['restriction', 'action'])), __('appeals.withdrawn'));
    }

    /** @return array<string, mixed> no moderator identity, no report details: the decision and its reason only */
    private function appeal(ModerationAppeal $a): array
    {
        return [
            'uuid' => $a->uuid,
            'status' => $a->status->value,
            'subject_type' => $a->subject_type->value,
            'subject' => $a->subject_uuid,
            'restriction_kind' => $a->restriction?->kind->value,
            'content_type' => $a->action?->subject_type,
            'statement' => $a->statement,
            'decision_reason' => $a->decision_reason,
            'decided_at' => $a->decided_at?->toIso8601String(),
            'withdrawn_at' => $a->withdrawn_at?->toIso8601String(),
            'created_at' => $a->created_at?->toIso8601String(),
        ];
    }
}
