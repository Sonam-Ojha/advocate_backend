<?php

namespace App\Services\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * A reporting range of calendar days in the platform timezone (Phase 17). Default: the last 30 days up to today. Timestamps
 * are compared in UTC (`fromUtc` … `toUtc`); DATE columns with the `Y-m-d` strings.
 */
final class AnalyticsRange
{
    public function __construct(
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
        public readonly string $timezone,
    ) {}

    public static function fromRequest(Request $request, int $defaultDays = 30): self
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $tz = UsageTracking::timezone();
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to'], $tz) : CarbonImmutable::now($tz);
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from'], $tz) : $to->subDays($defaultDays - 1);
        if ($from->gt($to)) {
            throw ValidationException::withMessages(['from' => __('analytics.errors.range_order')]);
        }
        $max = max(1, (int) config('legalworkspace.analytics.max_range_days', 400));
        if ($from->diffInDays($to) + 1 > $max) {
            throw ValidationException::withMessages(['from' => __('analytics.errors.range_too_long', ['days' => $max])]);
        }

        return new self($from->startOfDay(), $to->startOfDay(), $tz);
    }

    public static function of(string $from, string $to): self
    {
        $tz = UsageTracking::timezone();

        return new self(CarbonImmutable::parse($from, $tz)->startOfDay(), CarbonImmutable::parse($to, $tz)->startOfDay(), $tz);
    }

    public function fromDate(): string
    {
        return $this->from->toDateString();
    }

    public function toDate(): string
    {
        return $this->to->toDateString();
    }

    public function fromUtc(): CarbonImmutable
    {
        return $this->from->startOfDay()->utc();
    }

    public function toUtc(): CarbonImmutable
    {
        return $this->to->endOfDay()->utc();
    }

    /** The middle of the range (for the timezone offset of SqlDates). */
    public function middle(): CarbonImmutable
    {
        return $this->from->addSeconds(intdiv((int) $this->from->diffInSeconds($this->to->endOfDay()), 2));
    }

    public function localDate(string $column): string
    {
        return SqlDates::localDate($column, $this->timezone, $this->middle());
    }

    public function days(): int
    {
        return (int) $this->from->diffInDays($this->to) + 1;
    }

    /** @return list<string> every day of the range (YYYY-MM-DD) */
    public function dates(): array
    {
        $out = [];
        for ($d = $this->from; $d->lte($this->to); $d = $d->addDay()) {
            $out[] = $d->toDateString();
        }

        return $out;
    }

    /** @return list<string> every month of the range (YYYY-MM) */
    public function months(): array
    {
        $out = [];
        for ($m = $this->from->startOfMonth(); $m->lte($this->to); $m = $m->addMonthNoOverflow()) {
            $out[] = $m->format('Y-m');
        }

        return $out;
    }

    /** @return array{from: string, to: string, timezone: string, days: int} */
    public function payload(): array
    {
        return ['from' => $this->fromDate(), 'to' => $this->toDate(), 'timezone' => $this->timezone, 'days' => $this->days()];
    }
}
