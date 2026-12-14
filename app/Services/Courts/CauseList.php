<?php

namespace App\Services\Courts;

use App\Enums\CourtDataSource;
use App\Enums\HearingStatus;
use App\Models\CauseListItem;
use App\Models\Courtroom;
use App\Models\Hearing;
use App\Models\LegalCase;
use App\Models\User;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Cause list entries of a practice (Phase 12): which court room a case is
 * listed in on a day, and at which item number. Practice data: scope follows
 * the case (PracticeAccess); out of scope = 404. Entered by hand today; a
 * court data provider that returns cause lists would write the same rows
 * with its own source.
 */
class CauseList
{
    public function __construct(private readonly PracticeAccess $practice) {}

    /** @return Builder<CauseListItem> */
    public function items(PracticeContext $context): Builder
    {
        return CauseListItem::query()
            ->where('cause_list_items.organization_id', $context->organization->id)
            ->whereIn('cause_list_items.case_id', $this->practice->cases($context)->whereNull('cases.archived_at')->select('cases.id'));
    }

    public function find(PracticeContext $context, string $uuid): CauseListItem
    {
        return $this->items($context)->with(['legalCase', 'courtroom.court', 'author'])->where('cause_list_items.uuid', $uuid)->firstOrFail();
    }

    /**
     * Lists the case in a court room on a day. The same case, room and day
     * is one entry: saving it again changes its item number.
     *
     * @param  array{list_date: string, item_number: int, notes?: ?string}  $data
     * @return array{0: CauseListItem, 1: bool} the entry and whether it was created now
     */
    public function save(LegalCase $case, Courtroom $room, array $data, User $actor): array
    {
        $item = CauseListItem::query()
            ->where('case_id', $case->id)
            ->where('courtroom_id', $room->id)
            ->whereDate('list_date', $data['list_date'])
            ->first();
        $created = $item === null;

        $item ??= new CauseListItem;
        $item->organization_id = $case->organization_id;
        $item->case_id = $case->id;
        $item->courtroom_id = $room->id;
        $item->list_date = $data['list_date'];
        $item->item_number = (int) $data['item_number'];
        $item->notes = isset($data['notes']) ? (trim((string) $data['notes']) ?: null) : $item->notes;
        $item->hearing_id = $this->hearingOn($case, $data['list_date'])?->id;
        $item->source = CourtDataSource::Manual;
        $item->provider = null;
        if ($created) {
            $item->created_by = $actor->id;
        }
        $item->save();

        return [$item->setRelation('legalCase', $case)->setRelation('courtroom', $room)->load('author'), $created];
    }

    /** @param  array<string, mixed>  $data */
    public function update(CauseListItem $item, array $data): CauseListItem
    {
        if (array_key_exists('item_number', $data)) {
            $item->item_number = (int) $data['item_number'];
        }
        if (array_key_exists('notes', $data)) {
            $item->notes = trim((string) $data['notes']) ?: null;
        }
        $item->save();

        return $item;
    }

    /** The case's scheduled hearing on that day, if the diary has one. */
    private function hearingOn(LegalCase $case, string $date): ?Hearing
    {
        return Hearing::query()
            ->where('case_id', $case->id)
            ->where('status', HearingStatus::Scheduled->value)
            ->whereDate('hearing_date', $date)
            ->orderBy('id')
            ->first();
    }
}
