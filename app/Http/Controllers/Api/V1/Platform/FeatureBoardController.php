<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Enums\FeatureRequestStatus;
use App\Http\Controllers\Controller;
use App\Models\FeatureRequest;
use App\Services\Features\FeatureGate;
use App\Services\Platform\FeatureBoard;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The feature board for advocates and clients (Phase 18, D7): items meant for their role, their own votes, "coming soon" items and
 * the coming-soon labels of features that are switched off. Votes never reveal who voted.
 */
class FeatureBoardController extends Controller
{
    public function __construct(private readonly FeatureBoard $board, private readonly FeatureGate $gate) {}

    /** GET /api/v1/feature-board?status=&sort=top|new&page= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([FeatureRequestStatus::Open->value, FeatureRequestStatus::Planned->value,
                FeatureRequestStatus::InProgress->value, FeatureRequestStatus::Released->value])],
            'sort' => ['nullable', Rule::in(['top', 'new'])],
        ]);
        $user = $request->user();
        $page = $this->board->visibleTo($user)
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when(($data['sort'] ?? 'top') === 'top', fn ($q) => $q->orderByDesc('votes_count'))
            ->orderByDesc('id')
            ->paginate(Paginated::perPage($request));
        $voted = $this->board->votedIds($user, $page->getCollection()->pluck('id')->all());
        $soon = $this->board->visibleTo($user)->where('coming_soon', true)
            ->whereIn('status', [FeatureRequestStatus::Open->value, FeatureRequestStatus::Planned->value, FeatureRequestStatus::InProgress->value])
            ->orderBy('expected')->orderByDesc('votes_count')->limit(20)->get();
        $soonVoted = $this->board->votedIds($user, $soon->pluck('id')->all());

        return ApiResponse::success([
            ...Paginated::make($page, fn (FeatureRequest $r) => $this->board->present($r, in_array($r->id, $voted, true))),
            'coming_soon' => $soon->map(fn (FeatureRequest $r) => $this->board->present($r, in_array($r->id, $soonVoted, true)))->values()->all(),
            'feature_labels' => $this->gate->comingSoonLabels(app()->getLocale()),
        ]);
    }

    /** POST /api/v1/feature-board/{uuid}/vote */
    public function vote(Request $request, string $item): JsonResponse
    {
        $record = $this->board->vote($request->user(), $this->board->findVisible($request->user(), $item));

        return ApiResponse::success($this->board->present($record, true), __('feature_board.voted'));
    }

    /** DELETE /api/v1/feature-board/{uuid}/vote */
    public function unvote(Request $request, string $item): JsonResponse
    {
        $record = $this->board->unvote($request->user(), $this->board->findVisible($request->user(), $item));

        return ApiResponse::success($this->board->present($record, false), __('feature_board.unvoted'));
    }
}
