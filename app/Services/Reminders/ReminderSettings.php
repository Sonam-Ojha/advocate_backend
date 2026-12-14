<?php

namespace App\Services\Reminders;

use App\Models\Organization;
use App\Models\ReminderSetting;
use App\Models\User;

/**
 * A practice's hearing reminder timings: days before the hearing for the
 * advocate and for clients, the local send time, and whether clients get
 * reminders. Defaults: config('legalworkspace.reminders') (advocates 4 and
 * 3 days, clients 2 and 1 day, 09:00).
 */
class ReminderSettings
{
    /**
     * @return array{advocate_days: array<int, int>, client_days: array<int, int>, send_time: string, client_reminders: bool, customized: bool, timezone: string}
     */
    public function for(Organization $organization): array
    {
        $row = ReminderSetting::query()->where('organization_id', $organization->id)->first();

        return [
            'advocate_days' => $this->days($row?->advocate_days ?? config('legalworkspace.reminders.advocate_days')),
            'client_days' => $this->days($row?->client_days ?? config('legalworkspace.reminders.client_days')),
            'send_time' => (string) ($row?->send_time ?? config('legalworkspace.reminders.send_time')),
            'client_reminders' => (bool) ($row?->client_reminders ?? config('legalworkspace.reminders.client_reminders')),
            'customized' => $row !== null,
            'timezone' => self::timezone($organization),
        ];
    }

    /** @return array{advocate_days: array<int, int>, client_days: array<int, int>, send_time: string, client_reminders: bool} */
    public function defaults(): array
    {
        return [
            'advocate_days' => $this->days(config('legalworkspace.reminders.advocate_days')),
            'client_days' => $this->days(config('legalworkspace.reminders.client_days')),
            'send_time' => (string) config('legalworkspace.reminders.send_time'),
            'client_reminders' => (bool) config('legalworkspace.reminders.client_reminders'),
        ];
    }

    /**
     * @param  array{advocate_days: array<int, int>, client_days: array<int, int>, send_time: string, client_reminders: bool}  $data
     */
    public function update(Organization $organization, array $data, User $actor): void
    {
        $row = ReminderSetting::query()->where('organization_id', $organization->id)->first() ?? new ReminderSetting;
        $row->organization_id = $organization->id;
        $row->fill([
            'advocate_days' => $this->days($data['advocate_days']),
            'client_days' => $this->days($data['client_days']),
            'send_time' => $data['send_time'],
            'client_reminders' => (bool) $data['client_reminders'],
        ]);
        $row->updated_by = $actor->id;
        $row->save();
    }

    public function reset(Organization $organization): void
    {
        ReminderSetting::query()->where('organization_id', $organization->id)->delete();
    }

    public static function timezone(Organization $organization): string
    {
        return $organization->timezone ?: (string) config('legalworkspace.practice.default_timezone');
    }

    /** @return array<int, int> distinct, largest first */
    private function days(mixed $days): array
    {
        $days = array_values(array_unique(array_filter(array_map('intval', (array) $days), fn (int $d) => $d > 0)));
        rsort($days);

        return $days;
    }
}
