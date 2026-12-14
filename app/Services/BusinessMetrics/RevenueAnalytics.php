<?php

namespace App\Services\BusinessMetrics;

use App\Services\Analytics\AnalyticsRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Revenue dashboard (Phase 17 group D2, §17, D15; formulas in docs/BUSINESS_ANALYTICS.md "Revenue and subscription metrics").
 * Collected cash, by the day the money arrived (platform timezone), in the analytics currency:
 *
 *   gross       = Σ base_minor      of received real payments (list price before discounts)
 *   discounts   = Σ discount_minor
 *   tax         = Σ tax_minor
 *   collected   = Σ amount_minor    (= gross − discounts + tax, what the gateway received)
 *   refunds     = Σ confirmed refunds whose refund date is in the range (cash basis; group B's `payment_refunds`)
 *   net         = collected − refunds;   net excluding tax = net − tax
 *   ARPPU       = net ÷ distinct users with a received payment above zero in the range
 *   success rate = received ÷ (received + failed) of the attempts created in the range (cancelled and still-open attempts
 *                 are counted apart and left out of the rate)
 *   growth      = (current − previous) ÷ previous × 100, previous = the same number of days just before the range
 *
 * Payments through test gateways (`mock`) are left out of every figure above and reported under `test_data`. Other currencies
 * are counted, never added.
 */
final class RevenueAnalytics
{
    public const INTERVALS = ['day', 'week', 'month', 'quarter', 'year'];

    /**
     * @param  array{plan?: ?string, interval?: ?string}  $filters
     * @return array<string, mixed>
     */
    public function report(AnalyticsRange $range, array $filters = []): array
    {
        $plan = ($filters['plan'] ?? null) ?: null;
        $interval = ($filters['interval'] ?? null) ?: self::autoInterval($range);
        $previous = self::previousRange($range);

        $current = $this->summary($range, $plan, false);
        $before = $this->summary($previous, $plan, false);
        $test = $this->summary($range, $plan, true);

        $t = $current['totals'];
        $p = $before['totals'];

        return [
            'range' => $range->payload(),
            'previous_range' => $previous->payload(),
            'currency' => PaymentFacts::currency(),
            'interval' => $interval,
            'filters' => ['plan' => $plan],
            'basis' => 'collected_cash',
            'refunds_status' => PaymentFacts::refundStatus(),
            'totals' => $t,
            'previous' => $p,
            'growth_percent' => [
                'collected' => PaymentFacts::growth($t['collected_minor'], $p['collected_minor']),
                'net' => PaymentFacts::growth($t['net_minor'], $p['net_minor']),
                'payments' => PaymentFacts::growth($t['payments'], $p['payments']),
                'paying_users' => PaymentFacts::growth($t['paying_users'], $p['paying_users']),
            ],
            'attempts' => $this->attempts($range, $plan),
            'series' => $this->series($range, $interval, $current['daily'], $current['refunds_daily']),
            'by_plan' => $this->byPlan($range, $plan),
            'by_provider' => $this->byProvider($range, $plan),
            'test_data' => [
                'label' => 'test',
                'gateways' => PaymentFacts::testGateways(),
                'payments' => $test['totals']['payments'],
                'gross_minor' => $test['totals']['gross_minor'],
                'collected_minor' => $test['totals']['collected_minor'],
                'refunds_minor' => $test['totals']['refunds_minor'],
                'net_minor' => $test['totals']['net_minor'],
            ],
            'other_currencies' => ['payments' => $this->otherCurrencies($range, $plan)],
        ];
    }

    public static function autoInterval(AnalyticsRange $range): string
    {
        return match (true) {
            $range->days() <= 31 => 'day',
            $range->days() <= 92 => 'week',
            $range->days() <= 731 => 'month',
            default => 'quarter',
        };
    }

    /** The same number of days just before $range. */
    public static function previousRange(AnalyticsRange $range): AnalyticsRange
    {
        $to = $range->from->subDay();

        return AnalyticsRange::of($to->subDays($range->days() - 1)->toDateString(), $to->toDateString());
    }

    /** Received payments of the range (analytics currency), optionally one plan, real or test gateways. */
    public function receivedQuery(AnalyticsRange $range, ?string $plan, bool $test): Builder
    {
        $query = PaymentFacts::received()->where('payments.currency', PaymentFacts::currency())
            ->whereBetween('payments.paid_at', [$range->fromUtc(), $range->toUtc()]);
        PaymentFacts::whereTest($query, $test);
        if ($plan !== null) {
            $query->whereRaw(PaymentFacts::planKey().' = ?', [$plan]);
        }

        return $query;
    }

    /** Confirmed refunds dated in the range (analytics currency), or null when refunds cannot be read. */
    public function refundQuery(AnalyticsRange $range, ?string $plan, bool $test): ?array
    {
        $refunds = PaymentFacts::refunds();
        if ($refunds === null) {
            return null;
        }
        [$query, $date] = $refunds;
        $query->whereBetween($date, [$range->fromUtc(), $range->toUtc()])
            ->where(PaymentFacts::refundCurrencyColumn(), PaymentFacts::currency());
        PaymentFacts::whereTest($query, $test);
        if ($plan !== null) {
            $query->whereRaw(PaymentFacts::planKey().' = ?', [$plan]);
        }

        return [$query, $date];
    }

    /**
     * Daily sums and totals of one range.
     *
     * @return array{daily: array<string, array<string, int>>, refunds_daily: array<string, int>, totals: array<string, mixed>}
     */
    public function summary(AnalyticsRange $range, ?string $plan, bool $test): array
    {
        $daily = [];
        $refundsDaily = [];
        $totals = ['gross_minor' => 0, 'discounts_minor' => 0, 'tax_minor' => 0, 'collected_minor' => 0, 'payments' => 0];
        if (Schema::hasTable('payments')) {
            $day = $range->localDate('payments.paid_at');
            $rows = $this->receivedQuery($range, $plan, $test)
                ->selectRaw("{$day} as day, SUM(payments.base_minor) as gross, SUM(payments.discount_minor) as discounts, SUM(payments.tax_minor) as tax, SUM(payments.amount_minor) as collected, COUNT(*) as entries")
                ->groupByRaw($day)->get();
            foreach ($rows as $row) {
                $daily[(string) $row->day] = [
                    'gross_minor' => (int) $row->gross, 'discounts_minor' => (int) $row->discounts, 'tax_minor' => (int) $row->tax,
                    'collected_minor' => (int) $row->collected, 'payments' => (int) $row->entries,
                ];
                foreach ($totals as $key => $value) {
                    $totals[$key] = $value + $daily[(string) $row->day][$key];
                }
            }
        }

        $refunds = 0;
        $refundQuery = $this->refundQuery($range, $plan, $test);
        if ($refundQuery !== null) {
            [$query, $date] = $refundQuery;
            $day = $range->localDate($date);
            foreach ($query->selectRaw("{$day} as day, SUM(payment_refunds.amount_minor) as total")->groupByRaw($day)->get() as $row) {
                $refundsDaily[(string) $row->day] = (int) $row->total;
                $refunds += (int) $row->total;
            }
        }

        $payingUsers = Schema::hasTable('payments')
            ? (int) $this->receivedQuery($range, $plan, $test)->where('payments.amount_minor', '>', 0)->distinct()->count('payments.user_id')
            : 0;
        $net = $totals['collected_minor'] - $refunds;

        return [
            'daily' => $daily,
            'refunds_daily' => $refundsDaily,
            'totals' => [
                ...$totals,
                'refunds_minor' => $refunds,
                'net_minor' => $net,
                'net_excluding_tax_minor' => $net - $totals['tax_minor'],
                'paying_users' => $payingUsers,
                'arppu_minor' => $payingUsers > 0 ? intdiv($net, $payingUsers) : null,
            ],
        ];
    }

    /**
     * Payment attempts created in the range through real gateways (all currencies): received, failed, cancelled, open.
     *
     * @return array<string, mixed>
     */
    public function attempts(AnalyticsRange $range, ?string $plan): array
    {
        $out = ['total' => 0, 'succeeded' => 0, 'failed' => 0, 'cancelled' => 0, 'open' => 0, 'failed_amount_minor' => 0, 'success_rate_percent' => null];
        if (! Schema::hasTable('payments')) {
            return $out;
        }
        $query = PaymentFacts::whereTest(PaymentFacts::payments(), false)->whereBetween('payments.created_at', [$range->fromUtc(), $range->toUtc()]);
        if ($plan !== null) {
            $query->whereRaw(PaymentFacts::planKey().' = ?', [$plan]);
        }
        $currency = PaymentFacts::currency();
        $rows = $query->selectRaw('payments.status as status, payments.currency as currency, COUNT(*) as entries, SUM(payments.amount_minor) as total')
            ->groupBy('payments.status', 'payments.currency')->get();
        foreach ($rows as $row) {
            $n = (int) $row->entries;
            $out['total'] += $n;
            $status = (string) $row->status;
            $bucket = match (true) {
                in_array($status, PaymentFacts::receivedStatuses(), true) => 'succeeded',
                $status === 'failed' => 'failed',
                $status === 'cancelled' => 'cancelled',
                default => 'open',
            };
            $out[$bucket] += $n;
            if ($bucket === 'failed' && $row->currency === $currency) {
                $out['failed_amount_minor'] += (int) $row->total;
            }
        }
        $out['success_rate_percent'] = PaymentFacts::percent($out['succeeded'], $out['succeeded'] + $out['failed']);

        return $out;
    }

    /**
     * @param  array<string, array<string, int>>  $daily
     * @param  array<string, int>  $refundsDaily
     * @return list<array<string, mixed>>
     */
    public function series(AnalyticsRange $range, string $interval, array $daily, array $refundsDaily): array
    {
        $buckets = [];
        foreach ($range->dates() as $date) {
            $key = self::bucketOf($date, $interval);
            $buckets[$key] ??= ['period' => $key, 'start' => $date, 'end' => $date, 'gross_minor' => 0, 'discounts_minor' => 0,
                'tax_minor' => 0, 'collected_minor' => 0, 'refunds_minor' => 0, 'net_minor' => 0, 'payments' => 0];
            $buckets[$key]['end'] = $date;
            foreach ($daily[$date] ?? [] as $field => $value) {
                $buckets[$key][$field] += $value;
            }
            $buckets[$key]['refunds_minor'] += $refundsDaily[$date] ?? 0;
        }
        foreach ($buckets as &$bucket) {
            $bucket['net_minor'] = $bucket['collected_minor'] - $bucket['refunds_minor'];
        }

        return array_values($buckets);
    }

    /** Bucket key of a `Y-m-d` date: the day, the week's Monday, `Y-m`, `Y-Qn` or `Y`. */
    public static function bucketOf(string $date, string $interval): string
    {
        $d = CarbonImmutable::parse($date);

        return match ($interval) {
            'week' => $d->startOfWeek(CarbonImmutable::MONDAY)->toDateString(),
            'month' => $d->format('Y-m'),
            'quarter' => $d->format('Y').'-Q'.$d->quarter,
            'year' => $d->format('Y'),
            default => $date,
        };
    }

    /** @return list<array<string, mixed>> */
    public function byPlan(AnalyticsRange $range, ?string $plan): array
    {
        if (! Schema::hasTable('payments')) {
            return [];
        }
        $key = PaymentFacts::planKey();
        $rows = [];
        foreach ($this->receivedQuery($range, $plan, false)
            ->selectRaw("{$key} as plan_code, MAX(".PaymentFacts::planName().') as plan_name, COUNT(*) as entries, SUM(payments.amount_minor) as collected')
            ->groupByRaw($key)->get() as $row) {
            $rows[(string) $row->plan_code] = ['plan_code' => (string) $row->plan_code, 'plan_name' => (string) $row->plan_name,
                'payments' => (int) $row->entries, 'collected_minor' => (int) $row->collected, 'refunds_minor' => 0];
        }
        $refundQuery = $this->refundQuery($range, $plan, false);
        if ($refundQuery !== null) {
            foreach ($refundQuery[0]->selectRaw("{$key} as plan_code, MAX(".PaymentFacts::planName().') as plan_name, SUM(payment_refunds.amount_minor) as total')
                ->groupByRaw($key)->get() as $row) {
                $rows[(string) $row->plan_code] ??= ['plan_code' => (string) $row->plan_code, 'plan_name' => (string) $row->plan_name,
                    'payments' => 0, 'collected_minor' => 0, 'refunds_minor' => 0];
                $rows[(string) $row->plan_code]['refunds_minor'] += (int) $row->total;
            }
        }

        return $this->finish($rows);
    }

    /** @return list<array<string, mixed>> */
    public function byProvider(AnalyticsRange $range, ?string $plan): array
    {
        if (! Schema::hasTable('payments')) {
            return [];
        }
        $rows = [];
        foreach ($this->receivedQuery($range, $plan, false)
            ->selectRaw('payments.gateway as gateway, COUNT(*) as entries, SUM(payments.amount_minor) as collected')
            ->groupBy('payments.gateway')->get() as $row) {
            $rows[(string) $row->gateway] = ['gateway' => (string) $row->gateway, 'payments' => (int) $row->entries,
                'collected_minor' => (int) $row->collected, 'refunds_minor' => 0];
        }
        $refundQuery = $this->refundQuery($range, $plan, false);
        if ($refundQuery !== null) {
            foreach ($refundQuery[0]->selectRaw('payments.gateway as gateway, SUM(payment_refunds.amount_minor) as total')
                ->groupBy('payments.gateway')->get() as $row) {
                $rows[(string) $row->gateway] ??= ['gateway' => (string) $row->gateway, 'payments' => 0, 'collected_minor' => 0, 'refunds_minor' => 0];
                $rows[(string) $row->gateway]['refunds_minor'] += (int) $row->total;
            }
        }

        return $this->finish($rows);
    }

    /**
     * Adds net and share, sorted by net (largest first).
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function finish(array $rows): array
    {
        $total = 0;
        foreach ($rows as &$row) {
            $row['net_minor'] = $row['collected_minor'] - $row['refunds_minor'];
            $total += $row['net_minor'];
        }
        unset($row);
        foreach ($rows as &$row) {
            $row['share_percent'] = PaymentFacts::percent($row['net_minor'], $total);
        }
        unset($row);
        usort($rows, fn ($a, $b) => $b['net_minor'] <=> $a['net_minor'] ?: strcmp((string) reset($a), (string) reset($b)));

        return array_values($rows);
    }

    private function otherCurrencies(AnalyticsRange $range, ?string $plan): int
    {
        if (! Schema::hasTable('payments')) {
            return 0;
        }
        $query = PaymentFacts::whereTest(PaymentFacts::received(), false)->where('payments.currency', '<>', PaymentFacts::currency())
            ->whereBetween('payments.paid_at', [$range->fromUtc(), $range->toUtc()]);
        if ($plan !== null) {
            $query->whereRaw(PaymentFacts::planKey().' = ?', [$plan]);
        }

        return $query->count();
    }
}
