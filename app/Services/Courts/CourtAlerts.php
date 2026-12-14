<?php

namespace App\Services\Courts;

use App\Enums\CourtroomStatus;
use App\Enums\NotificationCategory;
use App\Models\CauseListItem;
use App\Models\CourtroomUpdate;
use App\Models\User;
use App\Services\Notifications\NotificationMessage;
use App\Services\Notifications\Notifier;

/**
 * "Your matter is coming up" (Phase 12). When a court room reports the item
 * it is hearing, the advocates of the cases listed in that room today at that
 * item, or within the next few items (CourtSettings::approachingItems()), are
 * told through the Notifier (category court_updates, the user's own channel
 * choices). One message per entry for "approaching" and one for "being
 * heard": the event key makes a repeat impossible. The person who made the
 * report is in the room and is not told about it.
 */
class CourtAlerts
{
    public function __construct(
        private readonly CourtSettings $settings,
        private readonly Notifier $notifier,
    ) {}

    /** @return int messages handed to the notifier */
    public function afterUpdate(CourtroomUpdate $update): int
    {
        if ($update->status !== CourtroomStatus::InProgress || $update->item_number === null) {
            return 0;
        }
        $current = $update->item_number;
        $room = $update->courtroom()->with('court')->first();
        if ($room === null) {
            return 0;
        }

        $items = CauseListItem::query()
            ->with(['legalCase.advocate', 'legalCase.team'])
            ->where('courtroom_id', $update->courtroom_id)
            ->whereDate('list_date', $update->board_date->toDateString())
            ->whereBetween('item_number', [$current, $current + $this->settings->approachingItems()])
            ->whereHas('legalCase', fn ($case) => $case->whereNull('cases.archived_at'))
            ->get();

        $sent = 0;
        foreach ($items as $item) {
            $case = $item->legalCase;
            $called = $item->item_number === $current;
            $kind = $called ? 'court.case_called' : 'court.case_approaching';
            $message = new NotificationMessage(
                NotificationCategory::CourtUpdates,
                $kind,
                [
                    'case' => (string) $case->title,
                    'court' => (string) $room->court->name,
                    'courtroom' => (string) $room->name,
                    'item' => (string) $item->item_number,
                    'current' => (string) $current,
                    'ahead' => (string) ($item->item_number - $current),
                ],
                ($called ? 'court:called:' : 'court:approaching:').$item->id.':'.$item->item_number,
                ['type' => 'court', 'case' => (string) $case->uuid, 'courtroom' => (string) $room->uuid],
                $case->organization_id,
            );

            $recipients = collect([$case->advocate])->merge($case->team)->filter()
                ->unique('id')
                ->reject(fn (User $user) => $user->id === $update->reported_by);
            foreach ($recipients as $user) {
                $sent += count($this->notifier->send($user, $message));
            }
        }

        return $sent;
    }
}
