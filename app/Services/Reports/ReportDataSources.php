<?php

namespace App\Services\Reports;

use App\Enums\ReportType;
use App\Services\Admin\AdminSearch;
use App\Services\Analytics\AnalyticsRange;
use App\Services\BusinessMetrics\MetricRows;
use App\Services\BusinessMetrics\PaymentFacts;
use App\Services\BusinessMetrics\RevenueAnalytics;
use App\Services\BusinessMetrics\SubscriptionMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Where each scheduled report type gets its rows (Phase 17, D18; docs/SCHEDULED_REPORTS.md). Revenue, subscriptions, payment
 * failures and upcoming expiries are this group's own (D2). The others belong to other work groups and are read through a
 * small adapter only when their service exists: user growth, feature usage, AI usage and cost and business expenses
 * (group D1, App\Services\Analytics\*), referral performance (group C, App\Services\Referrals\ReferralAnalytics). A type whose source does not
 * exist is `unavailable`: no figures are ever made up.
 *
 * Every report is a header + rows table; the schedule's `metrics` pick columns (null = all).
 */
final class ReportDataSources
{
    /** Columns of each type (also the allowed `metrics` keys). */
    public const COLUMNS = [
        'revenue' => ['period', 'gross_minor', 'discounts_minor', 'tax_minor', 'collected_minor', 'refunds_minor', 'net_minor', 'payments', 'currency'],
        'subscriptions' => MetricRows::HEADER,
        'user_growth' => ['date', 'advocates', 'clients', 'total'],
        'payment_failures' => ['payment', 'account', 'account_name', 'account_email', 'plan_code', 'gateway', 'amount_minor', 'currency', 'failure_code', 'created_at'],
        'upcoming_expiries' => ['account', 'account_name', 'account_email', 'status', 'plan_code', 'ends_at', 'cancel_at_period_end'],
        'ai_usage' => ['date', 'requests', 'input_tokens', 'output_tokens', 'token_cost_minor_estimated', 'infrastructure_minor_estimated', 'total_minor_estimated', 'currency'],
        'referrals' => ['section', 'key', 'registrations', 'qualified', 'rewarded', 'rejected'],
        'expenses' => ['section', 'key', 'total_minor', 'currency'],
        'feature_usage' => ['feature', 'events', 'user_days', 'users', 'adoption_percent'],
    ];

    /** Group C's referral analytics (read only when it exists): report(CarbonImmutable $fromDay, CarbonImmutable $toDay). */
    public const REFERRAL_SOURCES = ['App\Services\Referrals\ReferralAnalytics'];

    public function __construct(
        private readonly RevenueAnalytics $revenue,
        private readonly SubscriptionMetrics $metrics,
    ) {}

    /** @return list<string> */
    public function columns(ReportType $type): array
    {
        return self::COLUMNS[$type->value];
    }

    /** Null when the type's data source exists, else a reason code. */
    public function unavailableReason(ReportType $type): ?string
    {
        return match ($type) {
            ReportType::Revenue, ReportType::Subscriptions, ReportType::PaymentFailures => Schema::hasTable('payments') ? null : 'source_not_built',
            ReportType::UpcomingExpiries => Schema::hasTable('subscriptions') ? null : 'source_not_built',
            ReportType::UserGrowth => $this->has('App\Services\Analytics\GrowthAnalytics', 'growth') ? null : 'source_not_built',
            ReportType::FeatureUsage => $this->has('App\Services\Analytics\FeatureAnalytics', 'report') && Schema::hasTable('feature_usage_daily') ? null : 'source_not_built',
            ReportType::AiUsage => $this->has('App\Services\Analytics\AiCostAnalytics', 'report') ? null : 'source_not_built',
            ReportType::Expenses => $this->has('App\Services\Analytics\BusinessExpenses', 'monthly') && Schema::hasTable('business_expenses') ? null : 'source_not_built',
            ReportType::Referrals => $this->referralSource() !== null ? null : 'source_not_built',
        };
    }

    /** @return list<array<string, mixed>> */
    public function types(): array
    {
        return array_map(fn (ReportType $type) => [
            'type' => $type->value,
            'available' => ($reason = $this->unavailableReason($type)) === null,
            'reason' => $reason,
            'permission' => $type->permission()->value,
            'metrics' => $this->columns($type),
        ], ReportType::cases());
    }

    /**
     * The report table for a period. `filters`: `plan` (revenue, subscriptions), `days_ahead` (upcoming expiries, default 30).
     *
     * @param  array<string, mixed>  $filters
     * @return array{header: list<string>, rows: list<list<mixed>>}
     */
    public function build(ReportType $type, AnalyticsRange $range, array $filters, CarbonImmutable $generatedAt): array
    {
        $plan = isset($filters['plan']) && $filters['plan'] !== '' ? (string) $filters['plan'] : null;
        $currency = PaymentFacts::currency();
        $rows = match ($type) {
            ReportType::Revenue => array_map(fn ($r) => [$r['period'], $r['gross_minor'], $r['discounts_minor'], $r['tax_minor'], $r['collected_minor'],
                $r['refunds_minor'], $r['net_minor'], $r['payments'], $currency], $this->revenue->report($range, ['plan' => $plan, 'interval' => 'day'])['series']),
            ReportType::Subscriptions => MetricRows::from($this->metrics->report($range, ['plan' => $plan])),
            ReportType::PaymentFailures => $this->paymentFailures($range),
            ReportType::UpcomingExpiries => $this->upcomingExpiries($generatedAt, (int) ($filters['days_ahead'] ?? 30)),
            ReportType::UserGrowth => array_map(fn ($d) => [$d['date'], $d['advocates'], $d['clients'], $d['total']],
                app('App\Services\Analytics\GrowthAnalytics')->growth($range, ['role' => null, 'state' => null, 'plan' => null, 'verification' => null])['by_day']),
            ReportType::FeatureUsage => array_map(fn ($f) => [$f['feature'], $f['events'], $f['user_days'], $f['users'], $f['adoption_percent']],
                app('App\Services\Analytics\FeatureAnalytics')->report($range, ['role' => null, 'plan' => null, 'feature' => null])['features']),
            ReportType::AiUsage => array_map(fn ($d) => [$d['date'], $d['requests'], $d['input_tokens'], $d['output_tokens'], $d['token_cost_minor'],
                $d['infrastructure_minor'], $d['estimated_minor'], $currency], app('App\Services\Analytics\AiCostAnalytics')->report($range, [])['by_day']),
            ReportType::Expenses => $this->expenses($range, $currency),
            ReportType::Referrals => $this->referrals($range),
        };

        return ['header' => $this->columns($type), 'rows' => array_values($rows)];
    }

    /**
     * Keeps only the chosen columns (in the type's order).
     *
     * @param  array{header: list<string>, rows: list<list<mixed>>}  $table
     * @param  list<string>|null  $metrics
     * @return array{header: list<string>, rows: list<list<mixed>>}
     */
    public static function select(array $table, ?array $metrics): array
    {
        if ($metrics === null || $metrics === []) {
            return $table;
        }
        $keep = array_keys(array_filter($table['header'], fn ($column) => in_array($column, $metrics, true)));

        return [
            'header' => array_values(array_map(fn ($i) => $table['header'][$i], $keep)),
            'rows' => array_map(fn ($row) => array_values(array_map(fn ($i) => $row[$i] ?? null, $keep)), $table['rows']),
        ];
    }

    /** @return list<list<mixed>> failed attempts through real gateways created in the range (account level, masked) */
    private function paymentFailures(AnalyticsRange $range): array
    {
        return PaymentFacts::whereTest(PaymentFacts::payments(), false)
            ->join('users', 'users.id', '=', 'payments.user_id')
            ->where('payments.status', 'failed')
            ->whereBetween('payments.created_at', [$range->fromUtc(), $range->toUtc()])
            ->orderBy('payments.created_at')
            ->select(['payments.uuid', 'users.uuid as user_uuid', 'users.name', 'users.email', 'payments.gateway', 'payments.amount_minor',
                'payments.currency', 'payments.failure_code', 'payments.created_at'])
            ->selectRaw(PaymentFacts::planKey().' as plan_code')
            ->limit($this->maxRows())->get()
            ->map(fn ($r) => [$r->uuid, $r->user_uuid, $r->name, AdminSearch::maskEmail($r->email), $r->plan_code, $r->gateway,
                (int) $r->amount_minor, $r->currency, $r->failure_code, CarbonImmutable::parse((string) $r->created_at, 'UTC')->toIso8601String()])
            ->all();
    }

    /** @return list<list<mixed>> paid periods and trials ending within $days after $from (lifetime complimentary never ends) */
    private function upcomingExpiries(CarbonImmutable $from, int $days): array
    {
        $days = max(1, min(366, $days));
        $hasCancel = Schema::hasColumn('subscriptions', 'cancel_at_period_end');

        return DB::table('subscriptions')
            ->join('users', 'users.id', '=', 'subscriptions.user_id')
            ->leftJoin('subscription_plans', 'subscription_plans.id', '=', 'subscriptions.subscription_plan_id')
            ->whereNull('users.deleted_at')
            ->whereIn('subscriptions.status', ['active', 'grace', 'trial'])
            ->whereBetween('subscriptions.ends_at', [$from->utc(), $from->utc()->addDays($days)])
            ->orderBy('subscriptions.ends_at')
            ->select(['users.uuid', 'users.name', 'users.email', 'subscriptions.status', 'subscription_plans.code', 'subscriptions.ends_at'])
            ->when($hasCancel, fn ($q) => $q->addSelect('subscriptions.cancel_at_period_end'))
            ->limit($this->maxRows())->get()
            ->map(fn ($r) => [$r->uuid, $r->name, AdminSearch::maskEmail($r->email), $r->status, $r->code,
                CarbonImmutable::parse((string) $r->ends_at, 'UTC')->toIso8601String(), $hasCancel ? ((bool) $r->cancel_at_period_end ? 'yes' : 'no') : null])
            ->all();
    }

    /** @return list<list<mixed>> */
    private function expenses(AnalyticsRange $range, string $currency): array
    {
        $data = app('App\Services\Analytics\BusinessExpenses')->monthly($range);
        $rows = array_map(fn ($m) => ['month', $m['month'], $m['total_minor'], $currency], $data['by_month']);
        foreach ($data['by_category'] as $c) {
            $rows[] = ['category', $c['category'], $c['total_minor'], $currency];
        }
        $rows[] = ['total', 'all', $data['total_minor'], $currency];

        return $rows;
    }

    /** @return list<list<mixed>> registrations and qualifications per day, then the period totals (group C's figures) */
    private function referrals(AnalyticsRange $range): array
    {
        $source = $this->referralSource();
        if ($source === null) {
            return [];
        }
        $data = (array) app($source)->report($range->from, $range->to);
        $rows = array_map(fn ($d) => ['day', $d['date'] ?? null, $d['registrations'] ?? null, $d['qualified'] ?? null, null, null], $data['by_day'] ?? []);
        $t = (array) ($data['totals'] ?? []);
        $rows[] = ['total', 'all', $t['registrations'] ?? null, $t['qualified'] ?? null, $t['rewarded'] ?? null, $t['rejected'] ?? null];

        return $rows;
    }

    private function referralSource(): ?string
    {
        foreach (self::REFERRAL_SOURCES as $class) {
            if ($this->has($class, 'report') && Schema::hasTable('platform_referrals')) {
                return $class;
            }
        }

        return null;
    }

    private function has(string $class, string $method): bool
    {
        try {
            return class_exists($class) && method_exists($class, $method);
        } catch (Throwable) {
            return false;
        }
    }

    private function maxRows(): int
    {
        return max(1, (int) config('legalworkspace.admin.export_max_rows', 10000));
    }
}
