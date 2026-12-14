<?php

namespace App\Http\Controllers\Api\V1\Content;

use App\Enums\FeedbackCategory;
use App\Enums\FeedbackStatus;
use App\Enums\FeedbackType;
use App\Http\Controllers\Controller;
use App\Models\FeedbackItem;
use App\Services\Feedback\FeedbackItems;
use App\Services\Feedback\FeedbackPayloads;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** My feedback and feature requests (Phase 16, group C; advocates and clients, web and app). Someone else's item is a 404. */
class FeedbackController extends Controller
{
    public function __construct(
        private readonly FeedbackItems $feedback,
        private readonly FeedbackPayloads $payloads,
    ) {}

    /** GET /api/v1/feedback */
    public function index(Request $request): JsonResponse
    {
        $page = $this->feedback->ownedBy($request->user())->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (FeedbackItem $f) => $this->payloads->forUser($f)),
            'options' => [
                'types' => FeedbackType::values(),
                'categories' => FeedbackCategory::values(),
                'statuses' => FeedbackStatus::values(),
            ],
        ]);
    }

    /** POST /api/v1/feedback {type, category, title, description} */
    public function store(Request $request): JsonResponse
    {
        $config = config('legalworkspace.content.feedback');
        $data = $request->validate([
            'type' => ['required', Rule::in(FeedbackType::values())],
            'category' => ['required', Rule::in(FeedbackCategory::values())],
            'title' => ['required', 'string', 'min:3', 'max:'.(int) $config['max_title']],
            'description' => ['required', 'string', 'min:3', 'max:'.(int) $config['max_description']],
        ]);
        $item = $this->feedback->create($request->user(), $data);

        return ApiResponse::success($this->payloads->forUser($item), __('feedback.messages.created'), 201);
    }

    /** GET /api/v1/feedback/{feedback} */
    public function show(Request $request, string $feedback): JsonResponse
    {
        return ApiResponse::success($this->payloads->forUser($this->feedback->ownedBy($request->user())->where('uuid', $feedback)->firstOrFail()));
    }
}
