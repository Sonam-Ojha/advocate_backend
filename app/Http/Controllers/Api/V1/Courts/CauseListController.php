<?php

namespace App\Http\Controllers\Api\V1\Courts;

use App\Enums\ChamberPermission;
use App\Http\Controllers\Controller;
use App\Models\CauseListItem;
use App\Services\Courts\CauseList;
use App\Services\Courts\CourtBoard;
use App\Services\Courts\CourtDirectory;
use App\Services\Courts\CourtPayloads;
use App\Services\Courts\CourtSettings;
use App\Services\Practice\PracticeAccess;
use App\Support\Api\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Cause list entries of the practice (Phase 12): which court room a case is
 * listed in on a day and at which item number. Scope follows the case;
 * writes need the "hearings.manage" chamber permission.
 */
class CauseListController extends Controller
{
    /** Longest range one request may ask for (days). */
    public const MAX_DAYS = 62;

    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly CauseList $causeList,
        private readonly CourtDirectory $directory,
        private readonly CourtBoard $board,
        private readonly CourtSettings $settings,
        private readonly CourtPayloads $payloads,
    ) {}

    /** GET /api/v1/courts/cause-list — from, to (Y-m-d; default today + 30 days). Today's entries carry the room's current state. */
    public function index(Request $request): JsonResponse
    {
        $context = $this->practice->context($request->user());
        $today = $this->settings->todayString();
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = $data['from'] ?? $today;
        $to = $data['to'] ?? CarbonImmutable::parse($from)->addDays(30)->toDateString();
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > self::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => __('courts.validation.range', ['days' => self::MAX_DAYS])]);
        }

        $items = $this->causeList->items($context)->with(['legalCase', 'courtroom.court', 'author'])
            ->whereDate('cause_list_items.list_date', '>=', $from)
            ->whereDate('cause_list_items.list_date', '<=', $to)
            ->orderBy('cause_list_items.list_date')->orderBy('cause_list_items.courtroom_id')->orderBy('cause_list_items.item_number')
            ->limit(1000)->get();

        $todays = $items->filter(fn (CauseListItem $item) => $item->list_date->toDateString() === $today);
        $current = $this->board->currentFor($todays->pluck('courtroom_id')->unique()->values()->all(), $today);

        return ApiResponse::success([
            'from' => $from,
            'to' => $to,
            'today' => $today,
            'items' => $items->map(fn (CauseListItem $item) => $item->list_date->toDateString() === $today
                ? $this->payloads->causeItem($item, $current->get($item->courtroom_id), withPosition: true)
                : $this->payloads->causeItem($item))->all(),
        ]);
    }

    /** POST /api/v1/cases/{case}/cause-list — courtroom (uuid), list_date, item_number, notes. Same case, room and day = one entry. */
    public function store(Request $request, string $case): JsonResponse
    {
        $context = $this->practice->context($request->user());
        $record = $this->practice->findCase($context, $case);
        $this->practice->authorize($context, ChamberPermission::ManageHearings);
        if ($record->isArchived()) {
            throw ValidationException::withMessages(['case' => __('courts.case_archived')]);
        }
        $data = $request->validate([
            'courtroom' => ['required', 'uuid'],
            'list_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            'item_number' => ['required', 'integer', 'min:1', 'max:9999'],
            'notes' => ['nullable', 'string', 'max:200'],
        ]);
        $room = $this->directory->findCourtroom($data['courtroom']);

        [$item, $created] = $this->causeList->save($record, $room, $data, $request->user());

        return ApiResponse::success($this->payloads->causeItem($item), __('courts.cause_list_saved'), $created ? 201 : 200);
    }

    /** PATCH /api/v1/courts/cause-list/{item} — item_number, notes. */
    public function update(Request $request, string $item): JsonResponse
    {
        $context = $this->practice->context($request->user());
        $record = $this->causeList->find($context, $item);
        $this->practice->authorize($context, ChamberPermission::ManageHearings);
        $data = $request->validate([
            'item_number' => ['sometimes', 'required', 'integer', 'min:1', 'max:9999'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        return ApiResponse::success($this->payloads->causeItem($this->causeList->update($record, $data)), __('courts.cause_list_saved'));
    }

    /** DELETE /api/v1/courts/cause-list/{item} */
    public function destroy(Request $request, string $item): JsonResponse
    {
        $context = $this->practice->context($request->user());
        $record = $this->causeList->find($context, $item);
        $this->practice->authorize($context, ChamberPermission::ManageHearings);
        $record->delete();

        return ApiResponse::success(null, __('courts.cause_list_removed'));
    }
}
