<?php

namespace App\Services\Analytics;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Estimated profitability (Phase 17, D17, §22; docs/BUSINESS_ANALYTICS.md). Not audited financial statements:
 *
 *   gross revenue   = Σ amount of received payments (status paid / refunded / partially_refunded) paid in the range
 *   refunds         = Σ succeeded `payment_refunds` in the range (when that table exists — added by group B)
 *   net revenue     = gross revenue − refunds
 *   expenses        = Σ non-voided business_expenses spent in the range
 *   operating profit = net revenue − expenses;  margin = profit ÷ net revenue (when net revenue > 0)
 *
 * Only the analytics currency is summed (other currencies are counted apart). Payments through a test gateway (`mock`) are
 * test data: reported separately and never in revenue. AI and infrastructure cost trends come from the AI cost estimate and are
 * shown beside, not subtracted (record real AI bills as `ai_providers` expenses).
 */
final class Profitability
{
    public function __construct(private readonly BusinessExpenses $expenses, private readonly AiCostAnalytics $aiCost) {}

    /** @return array<string, mixed> */
    public function report(AnalyticsRange $range): array
    {
        $currency = AnalyticsQueries::currency();
        $tests = AnalyticsQueries::testGateways();
        $months = array_fill_keys($range->months(), null);
        $revenueByMonth = array_fill_keys($range->months(), 0);
        $refundsByMonth = array_fill_keys($range->months(), 0);
        $testByMonth = array_fill_keys($range->months(), 0);

        $gross = 0;
        $testGross = 0;
        $testPayments = 0;
        $payments = 0;
        $otherCurrencies = 0;
        if (Schema::hasTable('payments')) {
            $month = SqlDates::month($range->localDate('payments.paid_at'));
            $received = fn (): Builder => DB::table('payments')->whereIn('payments.status', AnalyticsQueries::RECEIVED_PAYMENT_STATUSES)
                ->whereNotNull('payments.paid_at')->whereBetween('payments.paid_at', [$range->fromUtc(), $range->toUtc()]);
            $rows = $received()->where('payments.currency', $currency)
                ->selectRaw("{$month} as month, payments.gateway as gateway, SUM(payments.amount_minor) as total, COUNT(*) as entries")
                ->groupByRaw("{$month}, payments.gateway")->get();
            foreach ($rows as $row) {
                if (in_array((string) $row->gateway, $tests, true)) {
                    $testGross += (int) $row->total;
                    $testPayments += (int) $row->entries;
                    if (array_key_exists($row->month, $testByMonth)) {
                        $testByMonth[$row->month] += (int) $row->total;
                    }
                } else {
                    $gross += (int) $row->total;
                    $payments += (int) $row->entries;
                    if (array_key_exists($row->month, $revenueByMonth)) {
                        $revenueByMonth[$row->month] += (int) $row->total;
                    }
                }
            }
            $otherCurrencies = $received()->where('payments.currency', '<>', $currency)->count();
        }

        [$refunds, $testRefunds, $refundStatus] = $this->refunds($range, $currency, $tests, $refundsByMonth);

        $expenses = $this->expenses->monthly($range);
        $expenseByMonth = [];
        foreach ($expenses['by_month'] as $m) {
            $expenseByMonth[$m['month']] = $m['total_minor'];
        }
        $ai = $this->aiCost->report($range, []);
        $aiByMonth = [];
        foreach ($ai['by_month'] as $m) {
            $aiByMonth[$m['month']] = $m;
        }

        $net = $gross - $refunds;
        $profit = $net - $expenses['total_minor'];
        $series = [];
        foreach (array_keys($months) as $m) {
            $netMonth = $revenueByMonth[$m] - $refundsByMonth[$m];
            $expenseMonth = $expenseByMonth[$m] ?? 0;
            $series[] = [
                'month' => $m,
                'gross_revenue_minor' => $revenueByMonth[$m],
                'refunds_minor' => $refundsByMonth[$m],
                'net_revenue_minor' => $netMonth,
                'expenses_minor' => $expenseMonth,
                'operating_profit_minor' => $netMonth - $expenseMonth,
                'ai_estimated_minor' => $aiByMonth[$m]['estimated_minor'] ?? 0,
                'ai_infrastructure_minor' => $aiByMonth[$m]['infrastructure_minor'] ?? 0,
                'test_revenue_minor' => $testByMonth[$m],
            ];
        }

        return [
            'range' => $range->payload(),
            'label' => 'estimated',
            'disclaimer' => __('analytics.profit_disclaimer'),
            'currency' => $currency,
            'totals' => [
                'gross_revenue_minor' => $gross,
                'payments' => $payments,
                'refunds_minor' => $refunds,
                'refunds_status' => $refundStatus,
                'net_revenue_minor' => $net,
                'expenses_minor' => $expenses['total_minor'],
                'operating_profit_minor' => $profit,
                'margin_percent' => $net > 0 ? round($profit * 100 / $net, 1) : null,
                'ai_estimated_minor' => $ai['estimated']['total_minor'],
                'ai_infrastructure_minor' => $ai['estimated']['infrastructure_minor'],
            ],
            'test_data' => [
                'label' => 'test',
                'gateways' => $tests,
                'payments' => $testPayments,
                'gross_minor' => $testGross,
                'refunds_minor' => $testRefunds,
            ],
            'expenses_by_category' => $expenses['by_category'],
            'by_month' => $series,
            'other_currencies' => ['payments' => $otherCurrencies, 'expenses' => $expenses['other_currencies']],
        ];
    }

    /**
     * Succeeded refunds in the range, read defensively from `payment_refunds` (group B) whatever its date column is called.
     *
     * @param  list<string>  $tests
     * @param  array<string, int>  $byMonth
     * @return array{0: int, 1: int, 2: string}
     */
    private function refunds(AnalyticsRange $range, string $currency, array $tests, array &$byMonth): array
    {
        if (! Schema::hasTable('payment_refunds') || ! Schema::hasColumn('payment_refunds', 'amount_minor')) {
            return [0, 0, 'not_available'];
        }
        $dateColumn = null;
        foreach (['succeeded_at', 'refunded_at', 'processed_at', 'completed_at', 'updated_at', 'created_at'] as $column) {
            if (Schema::hasColumn('payment_refunds', $column)) {
                $dateColumn = $column;
                break;
            }
        }
        if ($dateColumn === null) {
            return [0, 0, 'not_available'];
        }
        $query = DB::table('payment_refunds')->whereBetween("payment_refunds.{$dateColumn}", [$range->fromUtc(), $range->toUtc()]);
        if (Schema::hasColumn('payment_refunds', 'status')) {
            $query->whereIn('payment_refunds.status', ['succeeded', 'success', 'completed', 'processed']);
        }
        $linked = Schema::hasColumn('payment_refunds', 'payment_id');
        if ($linked) {
            $query->join('payments', 'payments.id', '=', 'payment_refunds.payment_id');
        }
        $currencyColumn = Schema::hasColumn('payment_refunds', 'currency') ? 'payment_refunds.currency' : ($linked ? 'payments.currency' : null);
        if ($currencyColumn !== null) {
            $query->where($currencyColumn, $currency);
        }
        $month = SqlDates::month($range->localDate("payment_refunds.{$dateColumn}"));
        $select = "{$month} as month, SUM(payment_refunds.amount_minor) as total";
        $rows = $linked
            ? $query->selectRaw($select.', payments.gateway as gateway')->groupByRaw("{$month}, payments.gateway")->get()
            : $query->selectRaw($select.", '' as gateway")->groupByRaw($month)->get();

        $real = 0;
        $test = 0;
        foreach ($rows as $row) {
            if (in_array((string) $row->gateway, $tests, true)) {
                $test += (int) $row->total;

                continue;
            }
            $real += (int) $row->total;
            if (array_key_exists($row->month, $byMonth)) {
                $byMonth[$row->month] += (int) $row->total;
            }
        }

        return [$real, $test, 'ready'];
    }
}
