<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\CourtDataSource;
use App\Enums\CourtReporterStatus;
use App\Enums\CourtReportingMode;
use App\Enums\CourtType;
use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Models\CauseListItem;
use App\Models\Court;
use App\Models\CourtCaseTracking;
use App\Models\CourtReporter;
use App\Models\CourtRequest;
use App\Models\Courtroom;
use App\Models\CourtroomUpdate;
use App\Models\User;
use App\Services\Courts\CourtDirectory;
use App\Services\Courts\CourtPayloads;
use App\Services\Courts\CourtProviders;
use App\Services\Courts\CourtReporters;
use App\Services\Courts\CourtSettings;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Super Admin court tracker console (Phase 12): figures, board settings, the
 * shared court directory, who may report to the board and the reports
 * themselves. Counts and account-level data only: never a case, a CNR, a
 * client or anything else from a practice.
 */
class CourtAdminController extends Controller
{
    public function __construct(
        private readonly CourtSettings $settings,
        private readonly CourtProviders $providers,
        private readonly CourtDirectory $directory,
        private readonly CourtReporters $reporters,
        private readonly CourtPayloads $payloads,
    ) {}

    /** GET /api/v1/admin/courts/overview */
    public function overview(): JsonResponse
    {
        $today = $this->settings->todayString();
        $since = now()->subDays(30);
        $active = $this->providers->active();
        $requests = CourtRequest::query()->where('created_at', '>=', $since)
            ->selectRaw('status, COUNT(*) AS aggregate')->groupBy('status')->toBase()->pluck('aggregate', 'status');

        return ApiResponse::success([
            'feature_enabled' => $this->settings->enabled(),
            'today' => $today,
            'provider' => $active ? ['key' => $active->key->value, 'label' => $active->key->label(), 'source' => $active->key->source()->value] : null,
            'directory' => [
                'courts' => Court::query()->where('is_active', true)->count(),
                'courtrooms' => Courtroom::query()->where('is_active', true)->count(),
                'inactive_courts' => Court::query()->where('is_active', false)->count(),
            ],
            'board' => [
                'reports_today' => CourtroomUpdate::query()->whereDate('board_date', $today)->count(),
                'rooms_today' => CourtroomUpdate::query()->whereDate('board_date', $today)->distinct()->count('courtroom_id'),
                'reporters_today' => CourtroomUpdate::query()->whereDate('board_date', $today)->whereNotNull('reported_by')->distinct()->count('reported_by'),
                'reports_30_days' => CourtroomUpdate::query()->where('created_at', '>=', $since)->count(),
            ],
            'reporters' => [
                'approved' => CourtReporter::query()->where('status', CourtReporterStatus::Approved->value)->count(),
                'blocked' => CourtReporter::query()->where('status', CourtReporterStatus::Blocked->value)->count(),
            ],
            // Counts only: which cases, and whose, stays inside each practice.
            'tracking' => [
                'cases_with_court_record' => CourtCaseTracking::query()->count(),
                'cause_list_entries_today' => CauseListItem::query()->whereDate('list_date', $today)->count(),
            ],
            'provider_requests_30_days' => [
                'succeeded' => (int) ($requests['succeeded'] ?? 0),
                'failed' => (int) ($requests['failed'] ?? 0),
            ],
            'official' => $this->settings->official(),
        ]);
    }

    /** GET /api/v1/admin/courts/settings */
    public function settings(): JsonResponse
    {
        return ApiResponse::success($this->settings->payload());
    }

    /** PATCH /api/v1/admin/courts/settings */
    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reporting_mode' => ['sometimes', 'required', Rule::enum(CourtReportingMode::class)],
            'approaching_items' => ['sometimes', 'required', 'integer', 'min:1', 'max:50'],
            'stale_minutes' => ['sometimes', 'required', 'integer', 'min:5', 'max:720'],
        ]);
        $this->settings->update($data, $request->user());

        return ApiResponse::success($this->settings->payload(), __('courts.settings_saved'));
    }

    /** GET /api/v1/admin/courts/directory — q, type, page; inactive courts and rooms included. */
    public function courts(Request $request): JsonResponse
    {
        $page = $this->directory->courts(trim((string) $request->query('q', '')), CourtType::tryFrom((string) $request->query('type', '')), withInactive: true)
            ->with('courtrooms')
            ->paginate(Paginated::perPage($request))->withQueryString();

        return ApiResponse::success(Paginated::make($page, fn (Court $court) => $this->payloads->court($court, withRooms: true, admin: true)));
    }

    /** POST /api/v1/admin/courts/directory */
    public function storeCourt(Request $request): JsonResponse
    {
        [$court, $created] = $this->directory->addCourt($request->validate($this->courtRules(false)), $request->user(), CourtDataSource::Manual);

        return ApiResponse::success(
            $this->payloads->court($court->load('courtrooms'), withRooms: true, admin: true),
            $created ? __('courts.court_added') : __('courts.court_already_listed'),
            $created ? 201 : 200,
        );
    }

    /** PATCH /api/v1/admin/courts/directory/{court} — rename, correct, deactivate / reactivate. */
    public function updateCourt(Request $request, string $court): JsonResponse
    {
        $record = $this->directory->findCourt($court, withInactive: true);
        $data = $request->validate([...$this->courtRules(true), 'is_active' => ['sometimes', 'boolean']]);

        return ApiResponse::success(
            $this->payloads->court($this->directory->updateCourt($record, $data)->load('courtrooms'), withRooms: true, admin: true),
            __('courts.court_saved'),
        );
    }

    /** POST /api/v1/admin/courts/directory/{court}/courtrooms */
    public function storeCourtroom(Request $request, string $court): JsonResponse
    {
        $record = $this->directory->findCourt($court, withInactive: true);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'judge_name' => ['nullable', 'string', 'max:150'],
        ]);
        [, $created] = $this->directory->addCourtroom($record, $data, $request->user());

        return ApiResponse::success(
            $this->payloads->court($record->load('courtrooms'), withRooms: true, admin: true),
            $created ? __('courts.courtroom_added') : __('courts.courtroom_already_listed'),
            $created ? 201 : 200,
        );
    }

    /** PATCH /api/v1/admin/courts/courtrooms/{courtroom} */
    public function updateCourtroom(Request $request, string $courtroom): JsonResponse
    {
        $room = $this->directory->findCourtroom($courtroom, withInactive: true);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'min:1', 'max:100'],
            'judge_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $this->directory->updateCourtroom($room, $data);

        return ApiResponse::success(
            $this->payloads->court($room->court->load('courtrooms'), withRooms: true, admin: true),
            __('courts.courtroom_saved'),
        );
    }

    /**
     * GET /api/v1/admin/courts/reporters — search (name, email, phone), status (approved | blocked | undecided), page.
     * Advocates with the decision made about them and how many reports they sent.
     */
    public function reporters(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['approved', 'blocked', 'undecided'])],
        ]);
        $search = trim((string) ($data['search'] ?? ''));
        $digits = (string) preg_replace('/\D/', '', $search);
        $status = (string) ($data['status'] ?? '');
        $decisions = CourtReporter::query()->select('user_id');

        $page = User::query()->role(PlatformRole::Advocate->value)
            ->when($search !== '', fn (Builder $q) => $q->where(function (Builder $w) use ($search, $digits) {
                Like::any($w, ['users.name', 'users.email'], $search);
                if (strlen($digits) >= 3) {
                    $w->orWhere('users.phone', 'like', '%'.$digits.'%');
                }
            }))
            ->when(in_array($status, ['approved', 'blocked'], true), fn (Builder $q) => $q->whereIn('users.id', (clone $decisions)->where('status', $status)))
            ->when($status === 'undecided', fn (Builder $q) => $q->whereNotIn('users.id', $decisions))
            ->orderBy('users.name')->orderBy('users.id')
            ->paginate(Paginated::perPage($request));

        $ids = collect($page->items())->pluck('id')->all();
        $rows = CourtReporter::query()->with('decider')->whereIn('user_id', $ids)->get()->keyBy('user_id');
        $counts = CourtroomUpdate::query()->whereIn('reported_by', $ids)
            ->selectRaw('reported_by, COUNT(*) AS reports, MAX(created_at) AS last_report')->groupBy('reported_by')->toBase()->get()->keyBy('reported_by');

        return ApiResponse::success([
            ...Paginated::make($page, fn (User $user) => $this->reporter($user, $rows->get($user->id), $counts->get($user->id))),
            'reporting_mode' => $this->settings->reportingMode()->value,
        ]);
    }

    /** PUT /api/v1/admin/courts/reporters/{user} — status: approved | blocked, reason (required to block). */
    public function decideReporter(Request $request, string $user): JsonResponse
    {
        $advocate = $this->advocate($user);
        $data = $request->validate([
            'status' => ['required', Rule::enum(CourtReporterStatus::class)],
            'reason' => ['nullable', 'string', 'max:300', Rule::requiredIf(fn () => $request->input('status') === CourtReporterStatus::Blocked->value)],
        ]);
        $row = $this->reporters->decide($advocate, CourtReporterStatus::from($data['status']), $data['reason'] ?? null, $request->user());

        return ApiResponse::success($this->reporter($advocate, $row->load('decider'), null, withCounts: false), __('courts.reporter_saved'));
    }

    /** DELETE /api/v1/admin/courts/reporters/{user} — back to the default of the reporting mode. */
    public function clearReporter(string $user): JsonResponse
    {
        $advocate = $this->advocate($user);
        $this->reporters->clear($advocate);

        return ApiResponse::success($this->reporter($advocate, null, null, withCounts: false), __('courts.reporter_cleared'));
    }

    /** GET /api/v1/admin/courts/updates — the newest board reports, to moderate them. */
    public function updates(Request $request): JsonResponse
    {
        $page = CourtroomUpdate::query()->with(['reporter', 'courtroom.court'])
            ->orderByDesc('id')
            ->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (CourtroomUpdate $update) => [
            ...$this->payloads->update($update),
            'board_date' => $update->board_date->toDateString(),
            'courtroom' => $this->payloads->courtroom($update->courtroom),
        ]));
    }

    /** DELETE /api/v1/admin/courts/updates/{update} — removes a wrong report; the room falls back to the one before it. */
    public function destroyUpdate(string $update): JsonResponse
    {
        CourtroomUpdate::query()->where('uuid', $update)->firstOrFail()->delete();

        return ApiResponse::success(null, __('courts.report_removed'));
    }

    /** @return array<string, mixed> */
    private function courtRules(bool $partial): array
    {
        $sometimes = $partial ? ['sometimes'] : [];

        return [
            'name' => [...$sometimes, 'required', 'string', 'min:3', 'max:200'],
            'type' => [...$sometimes, 'required', Rule::enum(CourtType::class)],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'state' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }

    private function advocate(string $uuid): User
    {
        return User::query()->role(PlatformRole::Advocate->value)->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function reporter(User $user, ?CourtReporter $row, ?object $counts, bool $withCounts = true): array
    {
        return [
            'uuid' => $user->uuid,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'decision' => $row ? [
                'status' => $row->status->value,
                'reason' => $row->reason,
                'decided_by' => $row->decider ? ['uuid' => $row->decider->uuid, 'name' => $row->decider->name] : null,
                'decided_at' => $row->updated_at?->toIso8601String(),
            ] : null,
            'state' => $this->reporters->state($user),
            ...($withCounts ? [
                'reports' => (int) ($counts->reports ?? 0),
                'last_report_at' => isset($counts->last_report) ? Carbon::parse($counts->last_report)->toIso8601String() : null,
            ] : []),
        ];
    }
}
