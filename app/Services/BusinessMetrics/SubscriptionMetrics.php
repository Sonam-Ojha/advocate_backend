<?php

namespace App\Services\BusinessMetrics;

use App\Enums\PlatformRole;
use App\Services\Analytics\AnalyticsQueries;
use App\Services\Analytics\AnalyticsRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Subscription business metrics (Phase 17 group D2, §18, D15; every formula in docs/BUSINESS_ANALYTICS.md "Revenue and
 * subscription metrics"). Recurring revenue (MRR / ARR, from PaidCoverage) is kept apart from collected cash (the revenue
 * dashboard). "Start" is the first moment of the range, "end" its last moment (or now, when the range ends today).
 *
 *   MRR = Σ monthly value of the paid periods covering the instant;  ARR = 12 × MRR
 *   subscriber churn = paying at start but not at end ÷ paying at start;  retention = 1 − churn (as kept ÷ start)
 *   revenue churn (gross) = Σ max(0, start MRR − end MRR) of the start subscribers ÷ start MRR
 *   net revenue retention = Σ end MRR of the start subscribers ÷ start MRR
 *   ARPU = end MRR ÷ advocates registered by the end;  ARPPU = end MRR ÷ paid subscribers at the end
 *   LTV (estimated) = ARPPU ÷ monthly churn, monthly churn = 1 − (1 − churn)^(30.4375 ÷ days in range); only with ≥ 3 months
 *                     of real payment history and a churn above zero, else `insufficient_data`
 *   trial conversion = trials started in the range that later made a real payment ÷ trials started in the range
 *   free-to-paid     = advocates registered in the range who made a real payment ÷ advocates registered in the range
 *
 * Counts of cancelled / expired subscriptions come from `subscription_events` (group A) when that table exists, else from the
 * current subscription rows (`basis` says which). A rate whose inputs are missing is null with a reason; nothing is estimated.
 */
final class SubscriptionMetrics
{
    public const HISTORY_MONTHS_FOR_LTV = 3;

    public function __construct(private readonly RevenueAnalytics $revenue) {}

    /**
     * @param  array{plan?: ?string}  $filters
     * @return array<string, mixed>
     */
    public function report(AnalyticsRange $range, array $filters = []): array
    {
        $plan = ($filters['plan'] ?? null) ?: null;
        $startAt = $range->from->startOfDay()->utc();
        $endAt = $range->to->endOfDay()->utc();
        $now = CarbonImmutable::now('UTC');
        if ($endAt->gt($now)) {
            $endAt = $now;
        }

        $coverage = PaidCoverage::load($startAt, $endAt);
        $atStart = $coverage->at($startAt, $plan);
        $atEnd = $coverage->at($endAt, $plan);
        $mrrStart = PaidCoverage::mrr($atStart);
        $mrrEnd = PaidCoverage::mrr($atEnd);

        $churn = $this->churn($atStart, $atEnd, $mrrStart);
        $perUser = $this->perUser($range, $endAt, $mrrEnd, count($atEnd), $churn['subscriber_churn']['value']);
        $events = $this->movements($range, $plan);
        $collected = $this->revenue->summary($range, $plan, false)['totals'];

        return [
            'range' => $range->payload(),
            'currency' => PaymentFacts::currency(),
            'filters' => ['plan' => $plan],
            'at' => ['start' => $startAt->toIso8601String(), 'end' => $endAt->toIso8601String()],
            'basis' => [
                'recurring_revenue' => 'payments_and_invoices',
                'new_and_renewed' => 'payments',
                'cancelled_and_expired' => $events['basis'],
                'trials' => 'subscriptions',
                'refunds' => PaymentFacts::refundStatus(),
            ],
            'excluded_from_recurring_revenue' => ['free_plans', 'trials', 'free_launch', 'complimentary', 'test_gateways'],
            'recurring' => [
                'mrr_minor' => $mrrEnd,
                'arr_minor' => 12 * $mrrEnd,
                'mrr_start_minor' => $mrrStart,
                'mrr_growth_percent' => PaymentFacts::growth($mrrEnd, $mrrStart),
                'active_paid_subscribers' => count($atEnd),
                'paid_subscribers_start' => count($atStart),
                'series' => $this->series($range, $coverage, $plan, $endAt),
            ],
            'collected' => [
                'collected_minor' => $collected['collected_minor'],
                'refunds_minor' => $collected['refunds_minor'],
                'net_minor' => $collected['net_minor'],
                'note' => 'cash_received_in_range',
            ],
            'movements' => $events['counts'],
            'trials' => $this->trials($range, $endAt),
            'conversion' => ['free_to_paid' => $this->freeToPaid($range)],
            'churn' => $churn,
            'per_user' => $perUser,
            'plans' => $this->plans($range, $atEnd, $plan),
            'complimentary' => $this->complimentary($range, $endAt),
        ];
    }

    /**
     * A figure with its status: `ready`, or `insufficient_data` with a reason code (the value is then null).
     *
     * @return array{value: int|float|null, status: string, reason: ?string}
     */
    public static function metric(int|float|null $value, ?string $reason = null): array
    {
        return ['value' => $value, 'status' => $value === null ? 'insufficient_data' : 'ready', 'reason' => $value === null ? $reason : null];
    }

    /** @return list<array<string, mixed>> MRR at the end of each month of the range (the last point is the range end) */
    private function series(AnalyticsRange $range, PaidCoverage $coverage, ?string $plan, CarbonImmutable $endAt): array
    {
        $out = [];
        foreach ($range->months() as $month) {
            $point = CarbonImmutable::parse($month.'-01', $range->timezone)->endOfMonth()->utc();
            if ($point->gt($endAt)) {
                $point = $endAt;
            }
            $users = $coverage->at($point, $plan);
            $mrr = PaidCoverage::mrr($users);
            $out[] = ['month' => $month, 'at' => $point->toIso8601String(), 'mrr_minor' => $mrr, 'arr_minor' => 12 * $mrr, 'paid_subscribers' => count($users)];
        }

        return $out;
    }

    /**
     * @param  array<int, array{monthly: float, plan: string}>  $atStart
     * @param  array<int, array{monthly: float, plan: string}>  $atEnd
     * @return array<string, mixed>
     */
    private function churn(array $atStart, array $atEnd, int $mrrStart): array
    {
        $start = count($atStart);
        $churned = 0;
        $lost = 0.0;
        $kept = 0.0;
        foreach ($atStart as $userId => $row) {
            $end = $atEnd[$userId]['monthly'] ?? 0.0;
            if (! isset($atEnd[$userId])) {
                $churned++;
            }
            $lost += max(0.0, $row['monthly'] - $end);
            $kept += $end;
        }
        $none = 'no_paid_subscribers_at_start';

        return [
            'subscribers_at_start' => $start,
            'churned_subscribers' => $churned,
            'subscriber_churn' => self::metric($start > 0 ? round($churned * 100 / $start, 1) : null, $none),
            'subscriber_retention' => self::metric($start > 0 ? round(($start - $churned) * 100 / $start, 1) : null, $none),
            'revenue_churn' => self::metric($mrrStart > 0 ? round($lost * 100 / $mrrStart, 1) : null, $none),
            'net_revenue_retention' => self::metric($mrrStart > 0 ? round($kept * 100 / $mrrStart, 1) : null, $none),
        ];
    }

    /** @return array<string, mixed> */
    private function perUser(AnalyticsRange $range, CarbonImmutable $endAt, int $mrrEnd, int $payers, int|float|null $churnPercent): array
    {
        $advocates = AnalyticsQueries::whereRole(DB::table('users')->whereNull('users.deleted_at')->where('users.created_at', '<=', $endAt),
            [PlatformRole::Advocate->value])->count();
        $arppu = $payers > 0 ? (int) round($mrrEnd / $payers) : null;

        $firstPayment = Schema::hasTable('payments')
            ? PaymentFacts::whereTest(PaymentFacts::received(), false)->where('payments.amount_minor', '>', 0)->min('payments.paid_at')
            : null;
        $historyMonths = $firstPayment === null ? 0.0
            : max(0.0, (float) CarbonImmutable::parse((string) $firstPayment, 'UTC')->diffInDays($endAt) / PaidCoverage::DAYS_PER_MONTH);

        $monthlyChurn = null;
        if ($churnPercent !== null && $churnPercent > 0) {
            $c = min(1.0, $churnPercent / 100);
            $monthlyChurn = 1 - (1 - $c) ** (PaidCoverage::DAYS_PER_MONTH / $range->days());
        }
        $reason = match (true) {
            $arppu === null => 'no_paid_subscribers',
            $historyMonths < self::HISTORY_MONTHS_FOR_LTV => 'less_than_3_months_history',
            $monthlyChurn === null || $monthlyChurn <= 0 => 'no_churn_observed',
            default => null,
        };

        return [
            'advocates' => $advocates,
            'arpu' => self::metric($advocates > 0 ? (int) round($mrrEnd / $advocates) : null, 'no_advocates'),
            'arppu' => self::metric($arppu, 'no_paid_subscribers'),
            'monthly_churn_percent' => $monthlyChurn === null ? null : round($monthlyChurn * 100, 2),
            'history_months' => round($historyMonths, 1),
            'ltv' => [...self::metric($reason === null ? (int) round($arppu / $monthlyChurn) : null, $reason), 'label' => 'estimated'],
        ];
    }

    /** @return array{basis: string, counts: array<string, int>} */
    private function movements(AnalyticsRange $range, ?string $plan): array
    {
        $counts = ['new' => 0, 'renewed' => 0, 'upgraded' => 0, 'other_paid' => 0, 'cancelled' => 0, 'cancel_requests' => 0, 'expired' => 0, 'trials_expired' => 0];
        if (Schema::hasTable('payments')) {
            foreach ($this->revenue->receivedQuery($range, $plan, false)->where('payments.amount_minor', '>', 0)
                ->selectRaw('payments.purpose as purpose, COUNT(*) as entries')->groupBy('payments.purpose')->get() as $row) {
                $key = match ((string) $row->purpose) {
                    'new' => 'new',
                    'renewal' => 'renewed',
                    'upgrade' => 'upgraded',
                    default => 'other_paid',
                };
                $counts[$key] += (int) $row->entries;
            }
        }

        $from = $range->fromUtc();
        $to = $range->toUtc();
        if (Schema::hasTable('subscription_events')) {
            $events = fn (): Builder => $this->eventsForPlan(DB::table('subscription_events')->whereBetween('subscription_events.created_at', [$from, $to]), $plan);
            $counts['cancelled'] = $events()->where('subscription_events.to_status', 'cancelled')->distinct()->count('subscription_events.subscription_id');
            $counts['cancel_requests'] = $events()->where('subscription_events.reason', 'cancel_requested')->distinct()->count('subscription_events.subscription_id');
            $counts['expired'] = $events()->where('subscription_events.to_status', 'expired')->whereIn('subscription_events.from_status', ['active', 'grace'])
                ->distinct()->count('subscription_events.subscription_id');
            $counts['trials_expired'] = $events()->where('subscription_events.to_status', 'expired')->where('subscription_events.from_status', 'trial')
                ->distinct()->count('subscription_events.subscription_id');

            return ['basis' => 'subscription_events', 'counts' => $counts];
        }

        // Before group A's history table: the current rows only (a subscription that changed again since is not seen).
        $rows = fn (): Builder => DB::table('subscriptions')
            ->when($plan !== null, fn (Builder $q) => $q->join('subscription_plans', 'subscription_plans.id', '=', 'subscriptions.subscription_plan_id')
                ->where('subscription_plans.code', $plan));
        $counts['cancelled'] = $rows()->where('subscriptions.status', 'cancelled')->whereBetween('subscriptions.updated_at', [$from, $to])->count();
        $counts['expired'] = $rows()->where('subscriptions.status', 'expired')->whereNotNull('subscriptions.subscription_plan_id')
            ->whereBetween('subscriptions.ends_at', [$from, $to])->count();
        $counts['trials_expired'] = $rows()->where('subscriptions.status', 'expired')->whereNull('subscriptions.subscription_plan_id')
            ->whereBetween('subscriptions.ends_at', [$from, $to])->count();

        return ['basis' => 'subscriptions_current_status', 'counts' => $counts];
    }

    private function eventsForPlan(Builder $query, ?string $plan): Builder
    {
        if ($plan === null || ! Schema::hasTable('subscription_plan_versions')) {
            return $query;
        }

        return $query->join('subscription_plan_versions', 'subscription_plan_versions.id', '=', 'subscription_events.plan_version_id')
            ->join('subscription_plans', 'subscription_plans.id', '=', 'subscription_plan_versions.subscription_plan_id')
            ->where('subscription_plans.code', $plan);
    }

    /** @return array<string, mixed> */
    private function trials(AnalyticsRange $range, CarbonImmutable $endAt): array
    {
        $cohort = fn (): Builder => DB::table('subscriptions')->whereNotNull('subscriptions.trial_started_at')
            ->whereBetween('subscriptions.trial_started_at', [$range->fromUtc(), $range->toUtc()]);
        $started = $cohort()->count();
        $converted = $started === 0 ? 0 : $cohort()->whereExists(fn (Builder $q) => PaymentFacts::whereTest($q->selectRaw('1')->from('payments')
            ->whereColumn('payments.user_id', 'subscriptions.user_id')
            ->whereIn('payments.status', PaymentFacts::receivedStatuses())
            ->where('payments.amount_minor', '>', 0)
            ->whereColumn('payments.paid_at', '>=', 'subscriptions.trial_started_at'), false))->count();

        if (Schema::hasTable('subscription_events')) {
            // Status at the end = the subscription's latest event up to then.
            $active = DB::table('subscription_events as e')->where('e.to_status', 'trial')
                ->whereRaw('e.id = (select max(e2.id) from subscription_events e2 where e2.subscription_id = e.subscription_id and e2.created_at <= ?)', [$endAt])
                ->count();
            $basis = 'subscription_events';
        } else {
            $active = DB::table('subscriptions')->where('status', 'trial')->where('ends_at', '>', $endAt)->count();
            $basis = 'subscriptions_current_status';
        }

        return [
            'started' => $started,
            'active_at_end' => $active,
            'active_basis' => $basis,
            'converted' => $converted,
            'conversion' => self::metric($started > 0 ? round($converted * 100 / $started, 1) : null, 'no_trials_started'),
            'note' => 'cohort_may_include_running_trials',
        ];
    }

    /** @return array<string, mixed> */
    private function freeToPaid(AnalyticsRange $range): array
    {
        $cohort = fn (): Builder => AnalyticsQueries::whereRole(DB::table('users')->whereNull('users.deleted_at')
            ->whereBetween('users.created_at', [$range->fromUtc(), $range->toUtc()]), [PlatformRole::Advocate->value]);
        $registered = $cohort()->count();
        $converted = $registered === 0 || ! Schema::hasTable('payments') ? 0
            : $cohort()->whereExists(fn (Builder $q) => PaymentFacts::whereTest($q->selectRaw('1')->from('payments')
                ->whereColumn('payments.user_id', 'users.id')
                ->whereIn('payments.status', PaymentFacts::receivedStatuses())
                ->where('payments.amount_minor', '>', 0), false))->count();

        return [
            'registered' => $registered,
            'converted' => $converted,
            ...self::metric($registered > 0 ? round($converted * 100 / $registered, 1) : null, 'no_registrations'),
        ];
    }

    /**
     * Plan popularity: paid subscribers and MRR at the end, and new / renewed payments in the range, per plan.
     *
     * @param  array<int, array{monthly: float, plan: string}>  $atEnd
     * @return list<array<string, mixed>>
     */
    private function plans(AnalyticsRange $range, array $atEnd, ?string $plan): array
    {
        $rows = [];
        $blank = fn (string $code) => ['plan_code' => $code, 'plan_name' => null, 'paid_subscribers' => 0, 'mrr_minor' => 0, 'payments_in_range' => 0];
        $monthly = [];
        foreach ($atEnd as $user) {
            $rows[$user['plan']] ??= $blank($user['plan']);
            $rows[$user['plan']]['paid_subscribers']++;
            $monthly[$user['plan']] = ($monthly[$user['plan']] ?? 0) + $user['monthly'];
        }
        foreach ($monthly as $code => $sum) {
            $rows[$code]['mrr_minor'] = (int) round($sum);
        }
        if (Schema::hasTable('payments')) {
            $key = PaymentFacts::planKey();
            foreach ($this->revenue->receivedQuery($range, $plan, false)->where('payments.amount_minor', '>', 0)
                ->selectRaw("{$key} as plan_code, MAX(".PaymentFacts::planName().') as plan_name, COUNT(*) as entries')->groupByRaw($key)->get() as $row) {
                $rows[(string) $row->plan_code] ??= $blank((string) $row->plan_code);
                $rows[(string) $row->plan_code]['payments_in_range'] = (int) $row->entries;
                $rows[(string) $row->plan_code]['plan_name'] = (string) $row->plan_name;
            }
        }
        $missing = array_keys(array_filter($rows, fn ($r) => $r['plan_name'] === null));
        if ($missing !== []) {
            $names = DB::table('subscription_plans')->whereIn('code', $missing)->pluck('name', 'code');
            foreach ($missing as $code) {
                $rows[$code]['plan_name'] = $names[$code] ?? null;
            }
        }
        $total = count($atEnd);
        foreach ($rows as &$row) {
            $row['share_percent'] = PaymentFacts::percent($row['paid_subscribers'], $total);
        }
        unset($row);
        usort($rows, fn ($a, $b) => $b['paid_subscribers'] <=> $a['paid_subscribers'] ?: $b['payments_in_range'] <=> $a['payments_in_range'] ?: strcmp($a['plan_code'], $b['plan_code']));

        return $rows;
    }

    /** @return array<string, int> */
    private function complimentary(AnalyticsRange $range, CarbonImmutable $endAt): array
    {
        if (! Schema::hasTable('complimentary_accesses')) {
            return ['lifetime_active' => 0, 'temporary_active' => 0, 'granted_in_range' => 0];
        }
        $active = fn (): Builder => DB::table('complimentary_accesses')->where('starts_at', '<=', $endAt)
            ->where(fn (Builder $w) => $w->whereNull('revoked_at')->orWhere('revoked_at', '>', $endAt));

        return [
            'lifetime_active' => $active()->whereNull('expires_at')->distinct()->count('user_id'),
            'temporary_active' => $active()->whereNotNull('expires_at')->where('expires_at', '>', $endAt)->distinct()->count('user_id'),
            'granted_in_range' => DB::table('complimentary_accesses')->whereBetween('created_at', [$range->fromUtc(), $range->toUtc()])->count(),
        ];
    }
}
