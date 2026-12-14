<?php

namespace App\Services\BusinessMetrics;

/**
 * The subscription metrics as flat `metric, value, unit, status, reason` rows (CSV export and scheduled reports).
 */
final class MetricRows
{
    public const HEADER = ['metric', 'value', 'unit', 'status', 'reason'];

    /**
     * @param  array<string, mixed>  $report  SubscriptionMetrics::report()
     * @return list<array{0: string, 1: int|float|string|null, 2: string, 3: string, 4: ?string}>
     */
    public static function from(array $report): array
    {
        $currency = (string) $report['currency'];
        $ready = fn (string $metric, int|float|null $value, string $unit) => [$metric, $value, $unit, 'ready', null];
        $metric = fn (string $name, array $m, string $unit) => [$name, $m['value'], $unit, $m['status'], $m['reason']];
        $r = $report['recurring'];
        $rows = [
            $ready('mrr_minor', $r['mrr_minor'], $currency),
            $ready('arr_minor', $r['arr_minor'], $currency),
            $ready('mrr_start_minor', $r['mrr_start_minor'], $currency),
            $ready('active_paid_subscribers', $r['active_paid_subscribers'], 'count'),
            $ready('paid_subscribers_start', $r['paid_subscribers_start'], 'count'),
            $ready('collected_net_minor', $report['collected']['net_minor'], $currency),
        ];
        foreach ($report['movements'] as $key => $value) {
            $rows[] = $ready("subscriptions_{$key}", $value, 'count');
        }
        $t = $report['trials'];
        $rows[] = $ready('trials_started', $t['started'], 'count');
        $rows[] = $ready('trial_users_at_end', $t['active_at_end'], 'count');
        $rows[] = $metric('trial_conversion', $t['conversion'], 'percent');
        $f = $report['conversion']['free_to_paid'];
        $rows[] = ['free_to_paid_conversion', $f['value'], 'percent', $f['status'], $f['reason']];
        $c = $report['churn'];
        $rows[] = $ready('churned_subscribers', $c['churned_subscribers'], 'count');
        $rows[] = $metric('subscriber_churn', $c['subscriber_churn'], 'percent');
        $rows[] = $metric('subscriber_retention', $c['subscriber_retention'], 'percent');
        $rows[] = $metric('revenue_churn', $c['revenue_churn'], 'percent');
        $rows[] = $metric('net_revenue_retention', $c['net_revenue_retention'], 'percent');
        $u = $report['per_user'];
        $rows[] = $metric('arpu_minor', $u['arpu'], $currency);
        $rows[] = $metric('arppu_minor', $u['arppu'], $currency);
        $rows[] = $metric('ltv_minor_estimated', $u['ltv'], $currency);
        foreach ($report['plans'] as $plan) {
            $rows[] = $ready('plan_paid_subscribers:'.$plan['plan_code'], $plan['paid_subscribers'], 'count');
        }
        foreach ($report['complimentary'] as $key => $value) {
            $rows[] = $ready("complimentary_{$key}", $value, 'count');
        }

        return $rows;
    }
}
