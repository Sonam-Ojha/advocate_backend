<?php

namespace App\Http\Controllers\Api\V1\Admin\Control;

use App\Enums\FeatureRequestStatus;
use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Models\FeatureRequest;
use App\Models\FeatureVote;
use App\Models\FeedbackItem;
use App\Models\User;
use App\Services\Platform\FeatureBoard;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Feature board management (Phase 18, D7): items, status, coming soon, merge and promotion of feedback. Counts only: the console
 * never lists who voted, only how many advocates and clients did.
 */
class FeatureBoardAdminController extends Controller
{
    public function __construct(private readonly FeatureBoard $board) {}

    /** GET /api/v1/admin/feature-board?status=&coming_soon=&search=&page= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(FeatureRequestStatus::values())],
            'coming_soon' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $page = FeatureRequest::query()->with(['mergedInto', 'sourceFeedback'])
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when(isset($data['coming_soon']), fn ($q) => $q->where('coming_soon', (bool) $data['coming_soon']))
            ->when($data['search'] ?? null, function ($q, $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn ($w) => $w->where('title_en', 'like', $like)->orWhere('title_hi', 'like', $like));
            })
            ->orderByDesc('votes_count')->orderByDesc('id')
            ->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (FeatureRequest $r) => $this->board->present($r, admin: true)),
            'summary' => $this->summary(),
        ]);
    }

    /** GET /api/v1/admin/feature-board/{uuid} */
    public function show(string $item): JsonResponse
    {
        return ApiResponse::success($this->detail($this->find($item)));
    }

    /** POST /api/v1/admin/feature-board */
    public function store(Request $request): JsonResponse
    {
        $record = $this->board->create($this->validated($request), $request->user());

        return ApiResponse::success($this->detail($record), __('feature_board.created'), 201);
    }

    /** PATCH /api/v1/admin/feature-board/{uuid} */
    public function update(Request $request, string $item): JsonResponse
    {
        $record = $this->board->update($this->find($item), $this->validated($request, partial: true), $request->user());

        return ApiResponse::success($this->detail($record), __('feature_board.updated'));
    }

    /** POST /api/v1/admin/feature-board/{uuid}/status {status, reason} */
    public function status(Request $request, string $item): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(array_values(array_diff(FeatureRequestStatus::values(), ['merged'])))],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $record = $this->board->setStatus($this->find($item), FeatureRequestStatus::from($data['status']), $data['reason'], $request->user());

        return ApiResponse::success($this->detail($record), __('feature_board.updated'));
    }

    /** POST /api/v1/admin/feature-board/{uuid}/merge {into, reason} */
    public function merge(Request $request, string $item): JsonResponse
    {
        $data = $request->validate(['into' => ['required', 'uuid'], 'reason' => ['required', 'string', 'min:3', 'max:500']]);
        $target = $this->board->merge($this->find($item), $this->find($data['into']), $data['reason'], $request->user());

        return ApiResponse::success($this->detail($target), __('feature_board.merged'));
    }

    /** POST /api/v1/admin/feedback/{uuid}/promote — a feedback item becomes a board item (the feedback stays as it is). */
    public function promote(Request $request, string $feedback): JsonResponse
    {
        $source = FeedbackItem::query()->where('uuid', $feedback)->firstOrFail();
        $data = $this->validated($request, partial: true);
        $data['title_en'] ??= mb_substr($source->title, 0, 200);
        $data['description_en'] ??= $source->description;
        $record = $this->board->create($data, $request->user(), $source);

        return ApiResponse::success($this->detail($record), __('feature_board.created'), 201);
    }

    private function find(string $uuid): FeatureRequest
    {
        return FeatureRequest::query()->with(['mergedInto', 'sourceFeedback'])->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'title_en' => [$req, 'string', 'min:3', 'max:200'],
            'title_hi' => ['sometimes', 'nullable', 'string', 'max:200'],
            'description_en' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'description_hi' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'audience' => ['sometimes', Rule::in(FeatureBoard::AUDIENCES)],
            'coming_soon' => ['sometimes', 'boolean'],
            'expected' => ['sometimes', 'nullable', 'date_format:Y-m'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
    }

    /** @return array<string, mixed> */
    private function detail(FeatureRequest $record): array
    {
        $byRole = FeatureVote::query()->where('feature_request_id', $record->id)
            ->join('model_has_roles', fn ($j) => $j->on('model_has_roles.model_id', '=', 'feature_votes.user_id')
                ->where('model_has_roles.model_type', (new User)->getMorphClass()))
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->whereIn('roles.name', [PlatformRole::Advocate->value, PlatformRole::Client->value])
            ->select('roles.name', DB::raw('COUNT(DISTINCT feature_votes.user_id) as total'))->groupBy('roles.name')
            ->pluck('total', 'name');

        return [
            ...$this->board->present($record->loadMissing(['mergedInto', 'sourceFeedback']), admin: true),
            'votes_by_role' => ['advocates' => (int) ($byRole[PlatformRole::Advocate->value] ?? 0), 'clients' => (int) ($byRole[PlatformRole::Client->value] ?? 0)],
        ];
    }

    /** @return array<string, int> */
    private function summary(): array
    {
        $counts = FeatureRequest::query()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'open' => (int) ($counts['open'] ?? 0),
            'planned' => (int) ($counts['planned'] ?? 0),
            'in_progress' => (int) ($counts['in_progress'] ?? 0),
            'released' => (int) ($counts['released'] ?? 0),
            'coming_soon' => FeatureRequest::query()->where('coming_soon', true)->count(),
            'votes' => FeatureVote::query()->count(),
        ];
    }
}
