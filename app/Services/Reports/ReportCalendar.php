<?php

namespace App\Services\Reports;

use App\Enums\ReportFrequency;
use App\Models\ReportSchedule;
use Carbon\CarbonImmutable;

/**
 * When a scheduled report runs and which days it covers (Phase 17, D18; docs/SCHEDULED_REPORTS.md). All in the schedule's
 * timezone. A schedule "occurs" on a day at its `run_time`:
 *
 *   daily   every day
 *   weekly  on each ISO weekday in `days_of_week` (1 = Monday … 7 = Sunday; default Monday)
 *   monthly on `days_of_month[0]` (default 1; 29–31 fall on the last day of shorter months)
 *   custom  on any listed weekday and on any listed day of the month (same clamping)
 *
 * The run at an occurrence covers the days since the previous occurrence up to the day before it: daily = yesterday,
 * weekly = the 7 days before, monthly on day 1 = the previous calendar month. Only the latest occurrence is generated
 * (no catch-up of older missed periods), and never one from before the schedule was created.
 */
final class ReportCalendar
{
    /** Days searched backwards / forwards for an occurrence (covers every monthly pattern). */
    private const SEARCH_DAYS = 70;

    public function occursOn(ReportSchedule $schedule, CarbonImmutable $date): bool
    {
        $weekdays = array_map('intval', $schedule->days_of_week ?? []);
        $monthDays = array_map('intval', $schedule->days_of_month ?? []);
        $onMonthDay = function (array $days) use ($date): bool {
            foreach ($days as $day) {
                if ($date->day === min(max(1, $day), $date->daysInMonth)) {
                    return true;
                }
            }

            return false;
        };

        return match ($schedule->frequency) {
            ReportFrequency::Daily => true,
            ReportFrequency::Weekly => in_array($date->dayOfWeekIso, $weekdays === [] ? [1] : $weekdays, true),
            ReportFrequency::Monthly => $onMonthDay([$monthDays[0] ?? 1]),
            ReportFrequency::Custom => in_array($date->dayOfWeekIso, $weekdays, true) || $onMonthDay($monthDays),
        };
    }

    /** The latest occurrence (local date + run time) at or before $now, or null. */
    public function latestOccurrence(ReportSchedule $schedule, CarbonImmutable $now): ?CarbonImmutable
    {
        $local = $now->setTimezone($schedule->timezone);
        for ($i = 0; $i <= self::SEARCH_DAYS; $i++) {
            $day = $local->startOfDay()->subDays($i);
            $at = $this->at($schedule, $day);
            if ($at->lte($local) && $this->occursOn($schedule, $day)) {
                return $at;
            }
        }

        return null;
    }

    /** The first occurrence after $now, or null. */
    public function nextOccurrence(ReportSchedule $schedule, CarbonImmutable $now): ?CarbonImmutable
    {
        $local = $now->setTimezone($schedule->timezone);
        for ($i = 0; $i <= self::SEARCH_DAYS; $i++) {
            $day = $local->startOfDay()->addDays($i);
            $at = $this->at($schedule, $day);
            if ($at->gt($local) && $this->occursOn($schedule, $day)) {
                return $at;
            }
        }

        return null;
    }

    /**
     * Days covered by the run at $occurrence (local `Y-m-d` strings).
     *
     * @return array{from: string, to: string}
     */
    public function periodFor(ReportSchedule $schedule, CarbonImmutable $occurrence): array
    {
        $day = $occurrence->setTimezone($schedule->timezone)->startOfDay();
        $previous = null;
        for ($i = 1; $i <= self::SEARCH_DAYS; $i++) {
            if ($this->occursOn($schedule, $day->subDays($i))) {
                $previous = $day->subDays($i);
                break;
            }
        }
        $to = $day->subDay();

        return ['from' => ($previous ?? $to)->toDateString(), 'to' => $to->toDateString()];
    }

    private function at(ReportSchedule $schedule, CarbonImmutable $day): CarbonImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', (string) ($schedule->run_time ?: '07:00')) + [1 => 0]);

        return $day->setTime($hour, $minute);
    }
}
