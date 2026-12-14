<?php

namespace App\Services\Courts;

use App\Enums\CourtDataSource;
use App\Enums\CourtProviderKey;
use App\Models\CauseListItem;
use App\Models\Court;
use App\Models\CourtCaseEntry;
use App\Models\CourtCaseTracking;
use App\Models\Courtroom;
use App\Models\CourtroomUpdate;
use App\Models\LegalCase;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * API shapes of the court tracker (Phase 12). Every record carries its
 * `source` (official | sandbox | manual | community) so clients can always
 * show where it came from. No internal ids.
 */
class CourtPayloads
{
    public function __construct(private readonly CourtBoard $board) {}

    /** @return array<string, mixed> */
    public function court(Court $court, bool $withRooms = false, bool $admin = false): array
    {
        return [
            'uuid' => $court->uuid,
            'name' => $court->name,
            'type' => $court->type->value,
            'city' => $court->city,
            'state' => $court->state,
            'is_active' => (bool) $court->is_active,
            ...($withRooms ? ['courtrooms' => $court->courtrooms
                ->filter(fn (Courtroom $room) => $admin || $room->is_active)
                ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()
                ->map(fn (Courtroom $room) => $this->courtroom($room, withCourt: false))->all()] : []),
        ];
    }

    /** @return array<string, mixed> */
    public function courtroom(Courtroom $room, bool $withCourt = true): array
    {
        return [
            'uuid' => $room->uuid,
            'name' => $room->name,
            'judge_name' => $room->judge_name,
            'is_active' => (bool) $room->is_active,
            ...($withCourt ? ['court' => $this->court($room->court)] : []),
        ];
    }

    /** @return array<string, mixed>|null */
    public function update(?CourtroomUpdate $update): ?array
    {
        if ($update === null) {
            return null;
        }

        return [
            'uuid' => $update->uuid,
            'status' => $update->status->value,
            'item_number' => $update->item_number,
            'case_reference' => $update->case_reference,
            'note' => $update->note,
            ...$this->source($update->source, $update->provider),
            'reported_by' => $update->reporter ? ['uuid' => $update->reporter->uuid, 'name' => $update->reporter->name] : null,
            'reported_at' => $update->created_at?->toIso8601String(),
            'stale' => $this->board->isStale($update),
        ];
    }

    /**
     * A room on the board with the practice's matters listed there today.
     *
     * @param  Collection<int, CauseListItem>  $items
     * @return array<string, mixed>
     */
    public function boardRoom(Courtroom $room, ?CourtroomUpdate $current, Collection $items): array
    {
        return [
            ...$this->courtroom($room),
            'current' => $this->update($current),
            'my_items' => $items->map(fn (CauseListItem $item) => [
                'uuid' => $item->uuid,
                'item_number' => $item->item_number,
                'case' => $this->caseRef($item->legalCase),
                ...$this->board->position($item, $current),
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function causeItem(CauseListItem $item, ?CourtroomUpdate $current = null, bool $withPosition = false): array
    {
        return [
            'uuid' => $item->uuid,
            'list_date' => $item->list_date->toDateString(),
            'item_number' => $item->item_number,
            'notes' => $item->notes,
            ...$this->source($item->source, $item->provider),
            'case' => $this->caseRef($item->legalCase),
            'courtroom' => $this->courtroom($item->courtroom),
            'added_by' => $item->author ? ['uuid' => $item->author->uuid, 'name' => $item->author->name] : null,
            'updated_at' => $item->updated_at?->toIso8601String(),
            ...($withPosition ? ['current' => $this->update($current), ...$this->board->position($item, $current)] : []),
        ];
    }

    /** @return array<string, mixed>|null */
    public function tracking(?CourtCaseTracking $tracking): ?array
    {
        if ($tracking === null) {
            return null;
        }
        $date = fn (string $field): ?string => $tracking->{$field}?->toDateString();

        return [
            'court_status' => $tracking->court_status,
            'stage' => $tracking->stage,
            'filing_number' => $tracking->filing_number,
            'registration_number' => $tracking->registration_number,
            'court_and_judge' => $tracking->court_and_judge,
            'first_hearing_date' => $date('first_hearing_date'),
            'next_hearing_date' => $date('next_hearing_date'),
            'decision_date' => $date('decision_date'),
            'disposal_nature' => $tracking->disposal_nature,
            ...$this->source($tracking->source, $tracking->provider),
            'synced_at' => $tracking->synced_at?->toIso8601String(),
            'last_sync_error' => $tracking->last_sync_error,
            'updated_by' => $tracking->editor ? ['uuid' => $tracking->editor->uuid, 'name' => $tracking->editor->name] : null,
            'updated_at' => $tracking->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<int, int>  $visibleDocuments  ids of the case documents the reader may open
     * @return array<string, mixed>
     */
    public function entry(CourtCaseEntry $entry, array $visibleDocuments = []): array
    {
        $document = $entry->document_id !== null && in_array($entry->document_id, $visibleDocuments, true) ? $entry->document : null;

        return [
            'uuid' => $entry->uuid,
            'kind' => $entry->kind->value,
            'entry_date' => $entry->entry_date->toDateString(),
            'title' => $entry->title,
            'details' => $entry->details,
            'next_date' => $entry->next_date?->toDateString(),
            'judge' => $entry->judge,
            'order_url' => $entry->order_url,
            'document' => $document ? ['uuid' => $document->uuid, 'title' => $document->title] : null,
            ...$this->source($entry->source, $entry->provider),
            'editable' => $entry->isManual(),
            'added_by' => $entry->author ? ['uuid' => $entry->author->uuid, 'name' => $entry->author->name] : null,
            'updated_at' => $entry->updated_at?->toIso8601String(),
        ];
    }

    /** @return array{uuid: string, title: string, case_number: ?string} */
    public function caseRef(LegalCase $case): array
    {
        return ['uuid' => $case->uuid, 'title' => $case->title, 'case_number' => $case->case_number];
    }

    /** @return array{uuid: string, name: string} */
    public function person(User $user): array
    {
        return ['uuid' => $user->uuid, 'name' => $user->name];
    }

    /** @return array{source: string, provider: ?string, provider_label: ?string} */
    private function source(CourtDataSource $source, ?string $provider): array
    {
        return [
            'source' => $source->value,
            'provider' => $provider,
            'provider_label' => $provider !== null ? CourtProviderKey::tryFrom($provider)?->label() : null,
        ];
    }
}
