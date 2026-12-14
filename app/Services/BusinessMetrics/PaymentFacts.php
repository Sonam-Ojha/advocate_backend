<?php

namespace App\Services\BusinessMetrics;

use App\Services\Analytics\AnalyticsQueries;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Shared, defensive reads of the billing tables for the revenue dashboard and the subscription metrics (Phase 17 group D2,
 * docs/BUSINESS_ANALYTICS.md "Revenue and subscription metrics"):
 *
 * - received payment = status `paid`, `refunded` or `partially_refunded` with a `paid_at` (money arrived; refunds are
 *   subtracted separately, on the date the provider confirmed them);
 * - test data = a payment through a test / sandbox gateway (`legalworkspace.analytics.test_gateways`, default `mock`):
 *   never in the main figures, reported apart as `test`;
 * - refunds come from `payment_refunds` (group B) when that table exists: only rows whose status is a success, linked to
 *   their payment; otherwise refunds are reported as `not_available` (never guessed).
 */
final class PaymentFacts
{
    /** Refund statuses that mean the provider confirmed the money went back. */
    public const REFUND_DONE_STATUSES = ['succeeded', 'success', 'completed', 'processed'];

    /** @return list<string> */
    public static function testGateways(): array
    {
        return AnalyticsQueries::testGateways();
    }

    public static function currency(): string
    {
        return AnalyticsQueries::currency();
    }

    /** @return list<string> */
    public static function receivedStatuses(): array
    {
        return AnalyticsQueries::RECEIVED_PAYMENT_STATUSES;
    }

    /** SQL: a JSON string value of $column at $key (SQLite, MySQL / MariaDB, PostgreSQL). */
    public static function jsonText(string $column, string $key): string
    {
        if (preg_match('/^[a-z_]+$/', $key) !== 1) {
            throw new RuntimeException('Invalid JSON key.');
        }
        $driver = DB::connection()->getDriverName();

        return match ($driver) {
            'sqlite' => "json_extract({$column}, '$.{$key}')",
            'mysql', 'mariadb' => "NULLIF(JSON_UNQUOTE(JSON_EXTRACT({$column}, '$.{$key}')), 'null')",
            'pgsql' => "(CAST({$column} AS json) ->> '{$key}')",
            default => throw new RuntimeException("Unsupported database driver for analytics: {$driver}"),
        };
    }

    /** SQL: the plan code of a payment as it was paid (plan snapshot), else the plan's code. Needs the `subscription_plans` join. */
    public static function planKey(): string
    {
        return 'COALESCE('.self::jsonText('payments.plan_snapshot', 'code').', subscription_plans.code)';
    }

    /** SQL: the plan name of a payment as it was paid (plan snapshot), else the plan's current name. */
    public static function planName(): string
    {
        return 'COALESCE('.self::jsonText('payments.plan_snapshot', 'name').', subscription_plans.name)';
    }

    /** `payments` joined with `subscription_plans` (for the plan key). */
    public static function payments(): Builder
    {
        return DB::table('payments')->join('subscription_plans', 'subscription_plans.id', '=', 'payments.subscription_plan_id');
    }

    /** Received payments (see the class comment), any gateway and currency. */
    public static function received(): Builder
    {
        return self::payments()->whereIn('payments.status', self::receivedStatuses())->whereNotNull('payments.paid_at');
    }

    /** Restricts to real ($test false) or test ($test true) gateways. */
    public static function whereTest(Builder $query, bool $test): Builder
    {
        return $test ? $query->whereIn('payments.gateway', self::testGateways()) : $query->whereNotIn('payments.gateway', self::testGateways());
    }

    /**
     * How `payment_refunds` looks (group B), or null when refunds cannot be read: the table, an amount and a payment link
     * are required.
     *
     * @return array{date: string, status: ?string, currency: ?string}|null
     */
    public static function refundShape(): ?array
    {
        $shape = null;
        if (Schema::hasTable('payment_refunds') && Schema::hasColumn('payment_refunds', 'amount_minor') && Schema::hasColumn('payment_refunds', 'payment_id')) {
            $columns = Schema::getColumnListing('payment_refunds');
            $date = null;
            foreach (['succeeded_at', 'refunded_at', 'processed_at', 'completed_at', 'updated_at', 'created_at'] as $candidate) {
                if (in_array($candidate, $columns, true)) {
                    $date = $candidate;
                    break;
                }
            }
            if ($date !== null) {
                $shape = [
                    'date' => $date,
                    'status' => in_array('status', $columns, true) ? 'status' : null,
                    'currency' => in_array('currency', $columns, true) ? 'currency' : null,
                ];
            }
        }

        return $shape;
    }

    /** `ready` when refunds can be read, else `not_available`. */
    public static function refundStatus(): string
    {
        return self::refundShape() === null ? 'not_available' : 'ready';
    }

    /**
     * Confirmed refunds joined with their payment and its plan (null when refunds cannot be read). The refund date column is
     * returned as the second element.
     *
     * @return array{0: Builder, 1: string}|null
     */
    public static function refunds(): ?array
    {
        $shape = self::refundShape();
        if ($shape === null) {
            return null;
        }
        $query = DB::table('payment_refunds')
            ->join('payments', 'payments.id', '=', 'payment_refunds.payment_id')
            ->join('subscription_plans', 'subscription_plans.id', '=', 'payments.subscription_plan_id');
        if ($shape['status'] !== null) {
            $query->whereIn('payment_refunds.status', self::REFUND_DONE_STATUSES);
        }
        $query->whereNotNull("payment_refunds.{$shape['date']}");

        return [$query, "payment_refunds.{$shape['date']}"];
    }

    /** SQL column holding a refund's currency (its own, else its payment's). */
    public static function refundCurrencyColumn(): string
    {
        $shape = self::refundShape();

        return ($shape['currency'] ?? null) !== null ? 'payment_refunds.currency' : 'payments.currency';
    }

    /**
     * Confirmed refund totals per payment id (one query), up to $until when given.
     *
     * @param  list<int>  $paymentIds
     * @return array<int, int>
     */
    public static function refundedByPayment(array $paymentIds, ?\DateTimeInterface $until = null): array
    {
        $refunds = self::refunds();
        if ($refunds === null || $paymentIds === []) {
            return [];
        }
        [$query, $date] = $refunds;
        if ($until !== null) {
            $query->where($date, '<=', $until);
        }
        $out = [];
        foreach (array_chunk($paymentIds, 500) as $chunk) {
            (clone $query)->whereIn('payment_refunds.payment_id', $chunk)
                ->selectRaw('payment_refunds.payment_id as payment_id, SUM(payment_refunds.amount_minor) as total')
                ->groupBy('payment_refunds.payment_id')->get()
                ->each(function ($row) use (&$out) {
                    $out[(int) $row->payment_id] = (int) $row->total;
                });
        }

        return $out;
    }

    /** Percentage change from $previous to $current (one decimal), null when there is nothing to compare with. */
    public static function growth(int|float $current, int|float $previous): ?float
    {
        return $previous > 0 ? round(($current - $previous) * 100 / $previous, 1) : null;
    }

    public static function percent(int|float $part, int|float $whole): ?float
    {
        return $whole > 0 ? round($part * 100 / $whole, 1) : null;
    }
}
