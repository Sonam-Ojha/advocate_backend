<?php

namespace App\Services\BusinessMetrics;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

/**
 * Paid periods behind the recurring revenue (Phase 17 group D2, D15). One period per received payment above zero through a
 * real gateway in the analytics currency (fully refunded payments are left out):
 *
 *   period  = the invoice's period_start … period_end (the term the payment bought; renewals paid early start when the
 *             running term ends), else paid_at + the plan duration
 *   months  = plan snapshot duration: `days` ÷ 30.4375 for day-based plans, else duration_months; without a snapshot duration,
 *             the invoice period in days ÷ 30.4375; else the plan's own duration
 *   monthly = (amount − tax − refunds confirmed by the end of the range) ÷ months
 *
 * A user's monthly value at an instant is that of the period covering it (the latest-starting one when an upgrade overlaps an
 * earlier term). Free plans, trials, complimentary access and free launch have no such payment, so they are never recurring
 * revenue. A period that ended is not counted while the subscriber is in grace (nothing was paid for it).
 */
final class PaidCoverage
{
    public const DAYS_PER_MONTH = 30.4375;

    /** @param list<array{user_id: int, plan: string, start: CarbonImmutable, end: CarbonImmutable, monthly: float, id: int}> $periods */
    private function __construct(private readonly array $periods) {}

    /** Paid periods that overlap $fromUtc … $toUtc. */
    public static function load(CarbonImmutable $fromUtc, CarbonImmutable $toUtc): self
    {
        if (! Schema::hasTable('payments')) {
            return new self([]);
        }
        $planColumns = Schema::getColumnListing('subscription_plans');
        $select = [
            'payments.id', 'payments.user_id', 'payments.amount_minor', 'payments.tax_minor', 'payments.plan_snapshot', 'payments.paid_at',
            'invoices.period_start', 'invoices.period_end', 'subscription_plans.duration_months as plan_months',
        ];
        if (in_array('duration_unit', $planColumns, true) && in_array('duration_days', $planColumns, true)) {
            $select[] = 'subscription_plans.duration_unit as plan_unit';
            $select[] = 'subscription_plans.duration_days as plan_days';
        }
        $query = PaymentFacts::whereTest(PaymentFacts::received(), false)
            ->leftJoin('invoices', 'invoices.payment_id', '=', 'payments.id')
            ->where('payments.currency', PaymentFacts::currency())
            ->where('payments.amount_minor', '>', 0)
            ->where('payments.status', '<>', 'refunded')
            ->where('payments.paid_at', '<=', $toUtc)
            ->where(fn ($w) => $w->where('invoices.period_end', '>=', $fromUtc)->orWhereNull('invoices.id'))
            ->select($select)
            ->selectRaw(PaymentFacts::planKey().' as plan_code');
        $rows = $query->get();
        $refunded = PaymentFacts::refundedByPayment($rows->pluck('id')->map(fn ($id) => (int) $id)->all(), $toUtc);

        $periods = [];
        foreach ($rows as $row) {
            $snapshot = is_string($row->plan_snapshot) ? (json_decode($row->plan_snapshot, true) ?: []) : (array) $row->plan_snapshot;
            $start = CarbonImmutable::parse((string) ($row->period_start ?? $row->paid_at), 'UTC');
            [$months, $days] = self::duration($snapshot, $row);
            $end = $row->period_end !== null
                ? CarbonImmutable::parse((string) $row->period_end, 'UTC')
                : ($days !== null ? $start->addDays($days) : $start->addMonthsNoOverflow(max(1, (int) round($months))));
            if ($end->lt($fromUtc) || $end->lte($start)) {
                continue;
            }
            $net = (int) $row->amount_minor - (int) $row->tax_minor - ($refunded[(int) $row->id] ?? 0);
            if ($net <= 0 || $months <= 0) {
                continue;
            }
            $periods[] = [
                'id' => (int) $row->id, 'user_id' => (int) $row->user_id, 'plan' => (string) $row->plan_code,
                'start' => $start, 'end' => $end, 'monthly' => $net / $months,
            ];
        }

        return new self($periods);
    }

    /**
     * Length of the bought term in months (fractional for day-based plans) and in days when the plan counts days.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array{0: float, 1: ?int}
     */
    public static function duration(array $snapshot, object $row): array
    {
        $unit = $snapshot['duration_unit'] ?? null;
        if ($unit === 'days' && (int) ($snapshot['duration_days'] ?? 0) > 0) {
            $days = (int) $snapshot['duration_days'];

            return [$days / self::DAYS_PER_MONTH, $days];
        }
        if ($unit !== 'days' && (int) ($snapshot['duration_months'] ?? 0) > 0) {
            return [(float) (int) $snapshot['duration_months'], null];
        }
        if (($row->period_start ?? null) !== null && ($row->period_end ?? null) !== null) {
            $seconds = CarbonImmutable::parse((string) $row->period_end, 'UTC')->getTimestamp() - CarbonImmutable::parse((string) $row->period_start, 'UTC')->getTimestamp();

            return [$seconds / 86400 / self::DAYS_PER_MONTH, null];
        }
        if (($row->plan_unit ?? null) === 'days' && (int) ($row->plan_days ?? 0) > 0) {
            return [(int) $row->plan_days / self::DAYS_PER_MONTH, (int) $row->plan_days];
        }

        return [(float) max(1, (int) ($row->plan_months ?? 1)), null];
    }

    /**
     * Each paying user's monthly value and plan at $atUtc, optionally only for one plan.
     *
     * @return array<int, array{monthly: float, plan: string}>
     */
    public function at(CarbonImmutable $atUtc, ?string $plan = null): array
    {
        $winner = [];
        foreach ($this->periods as $p) {
            if ($p['start']->gt($atUtc) || $p['end']->lte($atUtc)) {
                continue;
            }
            $current = $winner[$p['user_id']] ?? null;
            if ($current === null || $p['start']->gt($current['start']) || ($p['start']->eq($current['start']) && $p['id'] > $current['id'])) {
                $winner[$p['user_id']] = $p;
            }
        }
        $out = [];
        foreach ($winner as $userId => $p) {
            if ($plan === null || $p['plan'] === $plan) {
                $out[$userId] = ['monthly' => $p['monthly'], 'plan' => $p['plan']];
            }
        }

        return $out;
    }

    /** @param array<int, array{monthly: float, plan: string}> $users */
    public static function mrr(array $users): int
    {
        return (int) round(array_sum(array_column($users, 'monthly')));
    }
}
