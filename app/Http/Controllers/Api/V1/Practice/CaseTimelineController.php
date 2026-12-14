<?php

namespace App\Http\Controllers\Api\V1\Practice;

use App\Enums\CaseActivityType;
use App\Enums\ChamberPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Practice\TimelineEventRequest;
use App\Http\Resources\Practice\CaseActivityResource;
use App\Models\CaseActivity;
use App\Services\Practice\CaseActivityLogger;
use App\Services\Practice\PracticeAccess;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Case timeline and activity history (newest first). */
class CaseTimelineController extends Controller
{
    public function __construct(
        private readonly PracticeAccess $access,
        private readonly CaseActivityLogger $activity,
    ) {}

    /** GET /api/v1/cases/{case}/timeline?kind=events|activity */
    public function index(Request $request, string $case): JsonResponse
    {
        $record = $this->access->findCase($this->access->context($request->user()), $case);
        $kind = (string) $request->query('kind', '');

        $page = $record->activities()
            ->with('actor')
            ->when($kind === 'events', fn ($q) => $q->where('type', CaseActivityType::Event->value))
            ->when($kind === 'activity', fn ($q) => $q->where('type', '!=', CaseActivityType::Event->value))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate(Paginated::perPage($request))
            ->withQueryString();

        return ApiResponse::success(Paginated::make($page, fn (CaseActivity $a) => CaseActivityResource::make($a)->resolve($request)));
    }

    /** POST /api/v1/cases/{case}/timeline — adds an event typed by the advocate. */
    public function store(TimelineEventRequest $request, string $case): JsonResponse
    {
        $context = $this->access->contextWith($request->user(), ChamberPermission::ManageCases);
        $record = $this->access->findCase($context, $case);
        if ($record->isArchived()) {
            ApiAbort::with(__('practice.case_archived'), 'case_archived', 409);
        }

        $data = $request->validated();
        $entry = $this->activity->log(
            $record,
            CaseActivityType::Event,
            $context->user,
            clientVisible: (bool) $data['client_visible'],
            title: trim($data['title']),
            description: isset($data['description']) && trim($data['description']) !== '' ? trim($data['description']) : null,
            occurredAt: Carbon::parse($data['occurred_on'].' 12:00:00', 'UTC'),
        );
        $record->touch();

        return ApiResponse::success(CaseActivityResource::make($entry->load('actor'))->resolve($request), __('practice.event_created'), 201);
    }
}
