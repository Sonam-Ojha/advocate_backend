<?php

namespace App\Http\Controllers\Api\V1\Courts;

use App\Enums\CourtType;
use App\Http\Controllers\Controller;
use App\Models\Court;
use App\Services\Courts\CourtDirectory;
use App\Services\Courts\CourtPayloads;
use App\Services\Courts\CourtProviders;
use App\Services\Courts\CourtReporters;
use App\Services\Courts\CourtSettings;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The shared court directory for advocates (Phase 12) and the state of the
 * court tracker for the signed-in advocate. No practice data.
 */
class CourtDirectoryController extends Controller
{
    public function __construct(
        private readonly CourtDirectory $directory,
        private readonly CourtSettings $settings,
        private readonly CourtProviders $providers,
        private readonly CourtReporters $reporters,
        private readonly CourtPayloads $payloads,
    ) {}

    /** GET /api/v1/courts/status — where court data comes from and whether this advocate may report to the board. */
    public function status(Request $request): JsonResponse
    {
        $provider = $this->providers->active();

        return ApiResponse::success([
            'today' => $this->settings->todayString(),
            'timezone' => $this->settings->timezone(),
            // null = no court data provider: court data is entered by hand.
            'provider' => $provider ? [
                'key' => $provider->key->value,
                'label' => $provider->key->label(),
                'source' => $provider->key->source()->value,
            ] : null,
            'reporting' => [
                'mode' => $this->settings->reportingMode()->value,
                'state' => $this->reporters->state($request->user()),
            ],
            'approaching_items' => $this->settings->approachingItems(),
            'stale_minutes' => $this->settings->staleMinutes(),
            'official' => $this->settings->official(),
        ]);
    }

    /** GET /api/v1/courts — q, type, page → {items, pagination}, each court with its rooms. */
    public function index(Request $request): JsonResponse
    {
        $page = $this->directory->courts(trim((string) $request->query('q', '')), CourtType::tryFrom((string) $request->query('type', '')))
            ->with('courtrooms')
            ->paginate(Paginated::perPage($request))->withQueryString();

        return ApiResponse::success(Paginated::make($page, fn (Court $court) => $this->payloads->court($court, withRooms: true)));
    }

    /** POST /api/v1/courts — adds a court, or returns the one already listed under that name and city. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:200'],
            'type' => ['required', Rule::enum(CourtType::class)],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
        ]);
        [$court, $created] = $this->directory->addCourt($data, $request->user());

        return ApiResponse::success(
            $this->payloads->court($court->load('courtrooms'), withRooms: true),
            $created ? __('courts.court_added') : __('courts.court_already_listed'),
            $created ? 201 : 200,
        );
    }

    /** POST /api/v1/courts/{court}/courtrooms */
    public function storeCourtroom(Request $request, string $court): JsonResponse
    {
        $record = $this->directory->findCourt($court);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'judge_name' => ['nullable', 'string', 'max:150'],
        ]);
        [$room, $created] = $this->directory->addCourtroom($record, $data, $request->user());

        return ApiResponse::success(
            $this->payloads->courtroom($room),
            $created ? __('courts.courtroom_added') : __('courts.courtroom_already_listed'),
            $created ? 201 : 200,
        );
    }
}
