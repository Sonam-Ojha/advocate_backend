<?php

namespace App\Services\Courts;

use App\Enums\CourtDataSource;
use App\Enums\CourtroomStatus;
use App\Models\CauseListItem;
use App\Models\Court;
use App\Models\Courtroom;
use App\Models\CourtroomUpdate;
use App\Models\User;
use App\Services\Practice\PracticeContext;
use App\Support\Api\ApiAbort;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The live court room board (Phase 12): what each court room is doing today,
 * as reported by advocates in the room ("community") or, one day, by an
 * authorized court data provider ("official"). Shared by all advocates, so a
 * report holds only what is on the public cause list: an item number and a
 * case number, never a client's name. Reports are kept; the newest report of
 * a room and day is its current state.
 */
class CourtBoard
{
    /** Rooms listed when no court is chosen. */
    public const ACTIVE_LIMIT = 30;

    /** Earlier reports shown for one room. */
    public const HISTORY_LIMIT = 30;

    public function __construct(
        private readonly CourtSettings $settings,
        private readonly CourtReporters $reporters,
        private readonly CauseList $causeList,
        private readonly CourtAlerts $alerts,
    ) {}

    /**
     * Today's board. With a court: all its active rooms. Without: the rooms
     * the practice has matters in today, then the other rooms with a report today.
     *
     * @return array<int, array{room: Courtroom, current: ?CourtroomUpdate, items: Collection<int, CauseListItem>}>
     */
    public function rooms(?PracticeContext $context, ?Court $court = null): array
    {
        $today = $this->settings->todayString();
        $items = $context ? $this->myItems($context, $today) : collect();

        if ($court !== null) {
            $rooms = Courtroom::query()->where('court_id', $court->id)->where('is_active', true)->orderBy('name')->orderBy('id')->get()
                ->each(fn (Courtroom $room) => $room->setRelation('court', $court));
        } else {
            $mine = $items->keys()->all();
            $active = CourtroomUpdate::query()->whereDate('board_date', $today)->whereNotIn('courtroom_id', $mine ?: [0])
                ->selectRaw('courtroom_id, MAX(id) AS latest')->groupBy('courtroom_id')->orderByDesc('latest')->limit(self::ACTIVE_LIMIT)
                ->toBase()->pluck('courtroom_id')->all();
            $order = array_flip([...$mine, ...$active]);
            $rooms = Courtroom::query()->with('court')
                ->whereIn('courtrooms.id', array_keys($order))
                ->where('courtrooms.is_active', true)
                ->whereHas('court', fn (Builder $c) => $c->where('courts.is_active', true))
                ->get()
                ->sortBy(fn (Courtroom $room) => $order[$room->id])
                ->values();
        }

        $current = $this->currentFor($rooms->modelKeys(), $today);

        return $rooms->map(fn (Courtroom $room) => [
            'room' => $room,
            'current' => $current->get($room->id),
            'items' => $items->get($room->id, collect()),
        ])->all();
    }

    /**
     * One room today: its current state, the earlier reports and the practice's matters there.
     *
     * @return array{room: Courtroom, current: ?CourtroomUpdate, items: Collection<int, CauseListItem>, history: Collection<int, CourtroomUpdate>}
     */
    public function room(?PracticeContext $context, Courtroom $room): array
    {
        $today = $this->settings->todayString();
        $history = CourtroomUpdate::query()->with('reporter')
            ->where('courtroom_id', $room->id)->whereDate('board_date', $today)
            ->orderByDesc('id')->limit(self::HISTORY_LIMIT)->get();

        return [
            'room' => $room,
            'current' => $history->first(),
            'items' => $context ? $this->myItems($context, $today)->get($room->id, collect()) : collect(),
            'history' => $history,
        ];
    }

    /**
     * An advocate in the room reports what it is doing now.
     *
     * @param  array{status: CourtroomStatus, item_number?: ?int, case_reference?: ?string, note?: ?string}  $data
     */
    public function report(Courtroom $room, array $data, User $reporter): CourtroomUpdate
    {
        $state = $this->reporters->state($reporter);
        if ($state !== CourtReporters::ALLOWED) {
            ApiAbort::with(__("courts.reporting.{$state}"), "court_reporting_{$state}", 403);
        }

        $status = $data['status'];
        $hearing = $status === CourtroomStatus::InProgress;

        $update = CourtroomUpdate::query()->create([
            'courtroom_id' => $room->id,
            'board_date' => $this->settings->todayString(),
            'status' => $status,
            'item_number' => $hearing ? ($data['item_number'] ?? null) : null,
            'case_reference' => $hearing && isset($data['case_reference']) ? (trim((string) $data['case_reference']) ?: null) : null,
            'note' => isset($data['note']) ? (trim((string) $data['note']) ?: null) : null,
            'source' => CourtDataSource::Community,
            'reported_by' => $reporter->id,
            'created_at' => now(),
        ]);
        $update->setRelation('reporter', $reporter)->setRelation('courtroom', $room);

        $this->alerts->afterUpdate($update);

        return $update;
    }

    /**
     * Where a listed matter stands against the room's current report:
     * now | approaching | waiting | passed | unknown, and the items still ahead.
     *
     * @return array{state: string, ahead: ?int}
     */
    public function position(CauseListItem $item, ?CourtroomUpdate $current): array
    {
        if ($current === null || $current->status !== CourtroomStatus::InProgress || $current->item_number === null) {
            return ['state' => 'unknown', 'ahead' => null];
        }
        $ahead = $item->item_number - $current->item_number;

        return match (true) {
            $ahead === 0 => ['state' => 'now', 'ahead' => 0],
            $ahead < 0 => ['state' => 'passed', 'ahead' => null],
            $ahead <= $this->settings->approachingItems() => ['state' => 'approaching', 'ahead' => $ahead],
            default => ['state' => 'waiting', 'ahead' => $ahead],
        };
    }

    public function isStale(CourtroomUpdate $update): bool
    {
        return $update->created_at === null || $update->created_at->lt(now()->subMinutes($this->settings->staleMinutes()));
    }

    /**
     * The newest report of each room on the day.
     *
     * @param  array<int, int>  $roomIds
     * @return Collection<int, CourtroomUpdate> keyed by courtroom id
     */
    public function currentFor(array $roomIds, string $date): Collection
    {
        if ($roomIds === []) {
            return collect();
        }
        $latest = CourtroomUpdate::query()->whereIn('courtroom_id', $roomIds)->whereDate('board_date', $date)
            ->selectRaw('MAX(id) AS id')->groupBy('courtroom_id')->toBase()->pluck('id');

        return CourtroomUpdate::query()->with('reporter')->whereIn('id', $latest)->get()->keyBy('courtroom_id');
    }

    /**
     * The practice's cause list entries of the day, by court room.
     *
     * @return Collection<int, Collection<int, CauseListItem>>
     */
    private function myItems(PracticeContext $context, string $date): Collection
    {
        return $this->causeList->items($context)->with('legalCase')
            ->whereDate('cause_list_items.list_date', $date)
            ->orderBy('cause_list_items.item_number')->orderBy('cause_list_items.id')
            ->get()->groupBy('courtroom_id');
    }
}
