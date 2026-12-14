<?php

namespace App\Http\Controllers\Api\V1\Courts;

use App\Enums\CourtroomStatus;
use App\Http\Controllers\Controller;
use App\Models\CourtroomUpdate;
use App\Services\Courts\CourtBoard;
use App\Services\Courts\CourtDirectory;
use App\Services\Courts\CourtPayloads;
use App\Services\Courts\CourtSettings;
use App\Services\Practice\PracticeAccess;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The live court room board (Phase 12). Every advocate reads it; reporting
 * needs CourtReporters to allow it. A room's state is shared, the "my
 * matters" part of each answer comes from the reader's own practice
 * (X-Practice) and is never shown to anyone else.
 */
class CourtBoardController extends Controller
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly CourtBoard $board,
        private readonly CourtDirectory $directory,
        private readonly CourtSettings $settings,
        private readonly CourtPayloads $payloads,
    ) {}

    /** GET /api/v1/courts/board — ?court=<uuid>: that court's rooms; else my rooms today, then other rooms with a report today. */
    public function index(Request $request): JsonResponse
    {
        $court = $request->filled('court') ? $this->directory->findCourt((string) $request->query('court')) : null;
        $rooms = $this->board->rooms($this->practice->contextOrNull($request->user()), $court);

        return ApiResponse::success([
            'date' => $this->settings->todayString(),
            'court' => $court ? $this->payloads->court($court) : null,
            'rooms' => array_map(fn (array $row) => $this->payloads->boardRoom($row['room'], $row['current'], $row['items']), $rooms),
        ]);
    }

    /** GET /api/v1/courts/board/{courtroom} — the room now, today's earlier reports and my matters there. */
    public function show(Request $request, string $courtroom): JsonResponse
    {
        $room = $this->directory->findCourtroom($courtroom);
        $row = $this->board->room($this->practice->contextOrNull($request->user()), $room);

        return ApiResponse::success([
            'date' => $this->settings->todayString(),
            'room' => $this->payloads->boardRoom($row['room'], $row['current'], $row['items']),
            'history' => $row['history']->map(fn (CourtroomUpdate $update) => $this->payloads->update($update))->all(),
        ]);
    }

    /** POST /api/v1/courts/board/{courtroom}/updates — a report from the room (source "community"). */
    public function report(Request $request, string $courtroom): JsonResponse
    {
        $room = $this->directory->findCourtroom($courtroom);
        $data = $request->validate([
            'status' => ['required', Rule::enum(CourtroomStatus::class)],
            'item_number' => ['nullable', 'integer', 'min:1', 'max:9999', Rule::requiredIf(
                fn () => $request->input('status') === CourtroomStatus::InProgress->value && ! $request->filled('case_reference'))],
            // A case number as printed on the public cause list (it must contain a digit): never a party's name.
            'case_reference' => ['nullable', 'string', 'max:60', 'regex:/\d/', 'regex:/^[\pL\pN .,\/()&:\-]+$/u'],
            'note' => ['nullable', 'string', 'max:150'],
        ], [
            'case_reference.regex' => __('courts.validation.case_reference'),
            'item_number.required' => __('courts.validation.item_or_reference'),
        ]);
        $data['status'] = CourtroomStatus::from($data['status']);

        $this->board->report($room, $data, $request->user());
        $row = $this->board->room($this->practice->contextOrNull($request->user()), $room);

        return ApiResponse::success([
            'date' => $this->settings->todayString(),
            'room' => $this->payloads->boardRoom($row['room'], $row['current'], $row['items']),
            'history' => $row['history']->map(fn (CourtroomUpdate $update) => $this->payloads->update($update))->all(),
        ], __('courts.report_saved'), 201);
    }
}
