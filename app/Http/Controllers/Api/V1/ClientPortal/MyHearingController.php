<?php

namespace App\Http\Controllers\Api\V1\ClientPortal;

use App\Enums\HearingStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Hearings\HearingResource;
use App\Models\Hearing;
use App\Services\Hearings\HearingAccess;
use App\Services\Practice\ClientPortalAccess;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Hearings for clients (Phase 07): only the cases linked to their account
 * (ClientPortalAccess), never the advocate's preparation notes.
 */
class MyHearingController extends Controller
{
    public function __construct(
        private readonly ClientPortalAccess $portal,
        private readonly HearingAccess $access,
    ) {}

    /** GET /api/v1/my/hearings — upcoming scheduled hearings across the client's cases. */
    public function index(Request $request): JsonResponse
    {
        $today = now((string) config('legalworkspace.practice.default_timezone'))->toDateString();
        $items = $this->access->forClient($request->user())
            ->with('legalCase')
            ->where('hearings.status', HearingStatus::Scheduled->value)
            ->whereDate('hearings.hearing_date', '>=', $today)
            ->orderBy('hearings.hearing_date')
            ->orderByRaw('CASE WHEN hearings.hearing_time IS NULL THEN 1 ELSE 0 END')
            ->orderBy('hearings.hearing_time')
            ->limit(50)
            ->get();

        return ApiResponse::success(['items' => $items->map(fn (Hearing $h) => HearingResource::make($h)->forClient()->resolve($request))->all()]);
    }

    /** GET /api/v1/my/cases/{case}/hearings — the case's hearing history, latest first. */
    public function caseIndex(Request $request, string $case): JsonResponse
    {
        $record = $this->portal->findCase($request->user(), $case);
        $items = $record->hearings()
            ->with(['previous', 'next'])
            ->orderByDesc('hearing_date')
            ->orderByDesc('hearing_time')
            ->orderByDesc('id')
            ->get()
            ->each(fn (Hearing $h) => $h->setRelation('legalCase', $record));

        return ApiResponse::success(['items' => $items->map(fn (Hearing $h) => HearingResource::make($h)->forClient()->resolve($request))->all()]);
    }
}
