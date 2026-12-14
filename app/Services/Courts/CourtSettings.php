<?php

namespace App\Services\Courts;

use App\Enums\CourtReportingMode;
use App\Models\CourtSetting;
use App\Models\User;
use App\Services\Features\FeatureGate;
use Carbon\CarbonImmutable;

/**
 * Court tracker settings (Phase 12): the Super Admin's saved values
 * (court_settings, one row) ?? config('legalworkspace.courts').
 */
class CourtSettings
{
    public function row(): CourtSetting
    {
        return CourtSetting::query()->first() ?? new CourtSetting;
    }

    /** The `court_tracker` feature (FeatureGate, Phase 16): for this person, or the global switch without one. */
    public function enabled(?User $user = null): bool
    {
        return app(FeatureGate::class)->enabled('court_tracker', $user);
    }

    public function reportingMode(): CourtReportingMode
    {
        return $this->row()->reporting_mode
            ?? CourtReportingMode::tryFrom((string) config('legalworkspace.courts.reporting_mode'))
            ?? CourtReportingMode::All;
    }

    /** Tell an advocate when the court room is this many items (or fewer) before their matter. */
    public function approachingItems(): int
    {
        return max(1, min(50, (int) ($this->row()->approaching_items ?? config('legalworkspace.courts.approaching_items', 5))));
    }

    /** A board report older than this is shown as possibly out of date. */
    public function staleMinutes(): int
    {
        return max(5, min(720, (int) ($this->row()->stale_minutes ?? config('legalworkspace.courts.stale_minutes', 30))));
    }

    public function refreshCooldownSeconds(): int
    {
        return max(0, (int) config('legalworkspace.courts.refresh_cooldown_seconds', 60));
    }

    public function timezone(): string
    {
        return (string) config('legalworkspace.courts.timezone', 'Asia/Kolkata');
    }

    /** Today's court day (midnight UTC of the calendar date in the court timezone). */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $this->todayString(), 'UTC');
    }

    public function todayString(): string
    {
        return CarbonImmutable::now($this->timezone())->toDateString();
    }

    /**
     * Official public services an advocate can use by hand (links only; the server never fetches them).
     *
     * @return array<string, string|null>
     */
    public function official(): array
    {
        $official = (array) config('legalworkspace.courts.official', []);
        $link = fn (string $key): ?string => is_string($official[$key] ?? null) && str_starts_with($official[$key], 'https://') ? $official[$key] : null;

        return [
            'cnr_search_url' => $link('cnr_search_url'),
            'high_court_url' => $link('high_court_url'),
            'cause_list_url' => $link('cause_list_url'),
            'sms_number' => ($official['sms_number'] ?? null) ?: null,
            'sms_prefix' => ($official['sms_prefix'] ?? null) ?: null,
        ];
    }

    /** @param  array<string, mixed>  $data */
    public function update(array $data, User $actor): void
    {
        $row = $this->row();
        foreach (['reporting_mode', 'approaching_items', 'stale_minutes'] as $field) {
            if (array_key_exists($field, $data)) {
                $row->{$field} = $data[$field];
            }
        }
        $row->updated_by = $actor->id;
        $row->save();
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        $row = $this->row();

        return [
            'saved' => $row->exists,
            'reporting_mode' => $this->reportingMode()->value,
            'approaching_items' => $this->approachingItems(),
            'stale_minutes' => $this->staleMinutes(),
            'timezone' => $this->timezone(),
            'updated_at' => $row->updated_at?->toIso8601String(),
        ];
    }
}
