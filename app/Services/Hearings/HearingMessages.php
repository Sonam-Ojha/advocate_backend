<?php

namespace App\Services\Hearings;

use App\Enums\NotificationCategory;
use App\Models\Hearing;
use App\Models\HearingReminder;
use App\Models\LegalCase;
use App\Services\Notifications\NotificationMessage;

/**
 * Builds the notification messages about hearings. Parameters are plain
 * strings (case title, a neutral "dd/mm/yyyy · 10:30 · Court · Courtroom"
 * detail line) so every language can phrase the sentence itself.
 */
class HearingMessages
{
    public function reminder(HearingReminder $reminder): NotificationMessage
    {
        $hearing = $reminder->hearing;
        $days = $reminder->days_before;

        return new NotificationMessage(
            NotificationCategory::HearingReminders,
            $days === 1 ? 'hearings.reminder_tomorrow' : 'hearings.reminder',
            [...$this->params($hearing), 'days' => (string) $days],
            "reminder:{$reminder->id}",
            $this->data($hearing),
            $hearing->organization_id,
            $reminder->id,
        );
    }

    /**
     * Hearing updates for clients: scheduled | rescheduled | adjourned | adjourned_no_date | cancelled.
     *
     * @param  array<string, string>  $extra
     */
    public function update(Hearing $hearing, string $event, string $eventKey, array $extra = []): NotificationMessage
    {
        return new NotificationMessage(
            NotificationCategory::HearingUpdates,
            "hearings.{$event}",
            [...$this->params($hearing), ...$extra],
            $eventKey,
            $this->data($hearing),
            $hearing->organization_id,
        );
    }

    /**
     * @return array<string, string>
     */
    public function params(Hearing $hearing): array
    {
        /** @var LegalCase $case */
        $case = $hearing->legalCase;

        return [
            'case' => (string) $case->title,
            'date' => $hearing->hearing_date->format('d/m/Y'),
            'details' => $this->details($hearing),
        ];
    }

    public function details(Hearing $hearing): string
    {
        return implode(' · ', array_values(array_filter([
            $hearing->hearing_date->format('d/m/Y'),
            $hearing->time(),
            $hearing->court_name,
            $hearing->courtroom,
            $hearing->purpose,
        ], fn ($part) => $part !== null && $part !== '')));
    }

    /**
     * @return array<string, string>
     */
    private function data(Hearing $hearing): array
    {
        return ['case' => (string) $hearing->legalCase->uuid, 'hearing' => (string) $hearing->uuid];
    }
}
