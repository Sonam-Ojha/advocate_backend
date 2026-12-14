<?php

namespace App\Services\BusinessMetrics;

use App\Services\Admin\AdminSearch;
use App\Services\Analytics\AnalyticsRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * Drill-down of the revenue dashboard (Phase 17 group D2, §17): the payment records behind the figures, account level only
 * (name and masked contact, never practice data, never gateway ids). Needs `payments.view`. A payment is in the range when it
 * was received in it, or — not received — when it was created in it.
 */
final class RevenuePayments
{
    public const TEST_FILTERS = ['exclude', 'only', 'include'];

    /**
     * @param  array{plan?: ?string, gateway?: ?string, status?: ?string, test?: ?string}  $filters
     * @return array{items: list<array<string, mixed>>, pagination: array<string, int>}
     */
    public function list(AnalyticsRange $range, array $filters, int $page, int $perPage): array
    {
        $query = $this->query($range, $filters);
        $total = (clone $query)->count();
        $rows = $query->orderByRaw('COALESCE(payments.paid_at, payments.created_at) DESC')->orderByDesc('payments.id')
            ->forPage($page, $perPage)
            ->select([
                'payments.id', 'payments.uuid', 'payments.gateway', 'payments.status', 'payments.purpose', 'payments.base_minor',
                'payments.discount_minor', 'payments.tax_minor', 'payments.amount_minor', 'payments.currency', 'payments.failure_code',
                'payments.paid_at', 'payments.created_at', 'users.uuid as user_uuid', 'users.name as user_name', 'users.email as user_email',
                'users.phone as user_phone', 'invoices.number as invoice_number',
            ])
            ->selectRaw(PaymentFacts::planKey().' as plan_code, '.PaymentFacts::planName().' as plan_name')
            ->get();
        $refunded = PaymentFacts::refundedByPayment($rows->pluck('id')->map(fn ($id) => (int) $id)->all());
        $tests = PaymentFacts::testGateways();

        return [
            'items' => $rows->map(fn ($r) => [
                'uuid' => $r->uuid,
                'account' => [
                    'uuid' => $r->user_uuid,
                    'name' => $r->user_name,
                    'email' => AdminSearch::maskEmail($r->user_email),
                    'phone' => AdminSearch::maskPhone($r->user_phone),
                ],
                'plan' => ['code' => $r->plan_code, 'name' => $r->plan_name],
                'gateway' => $r->gateway,
                'test' => in_array((string) $r->gateway, $tests, true),
                'status' => $r->status,
                'purpose' => $r->purpose,
                'base_minor' => (int) $r->base_minor,
                'discount_minor' => (int) $r->discount_minor,
                'tax_minor' => (int) $r->tax_minor,
                'amount_minor' => (int) $r->amount_minor,
                'refunded_minor' => PaymentFacts::refundStatus() === 'ready' ? ($refunded[(int) $r->id] ?? 0) : null,
                'currency' => $r->currency,
                'failure_code' => $r->failure_code,
                'invoice_number' => $r->invoice_number,
                'paid_at' => self::iso($r->paid_at),
                'created_at' => self::iso($r->created_at),
            ])->values()->all(),
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))],
        ];
    }

    /** @param  array{plan?: ?string, gateway?: ?string, status?: ?string, test?: ?string}  $filters */
    public function query(AnalyticsRange $range, array $filters): Builder
    {
        $from = $range->fromUtc();
        $to = $range->toUtc();
        $query = PaymentFacts::payments()
            ->join('users', 'users.id', '=', 'payments.user_id')
            ->leftJoin('invoices', 'invoices.payment_id', '=', 'payments.id')
            ->where(fn (Builder $w) => $w->whereBetween('payments.paid_at', [$from, $to])
                ->orWhere(fn (Builder $o) => $o->whereNull('payments.paid_at')->whereBetween('payments.created_at', [$from, $to])));
        if (($filters['plan'] ?? null) !== null) {
            $query->whereRaw(PaymentFacts::planKey().' = ?', [$filters['plan']]);
        }
        if (($filters['gateway'] ?? null) !== null) {
            $query->where('payments.gateway', $filters['gateway']);
        }
        if (($filters['status'] ?? null) !== null) {
            $query->where('payments.status', $filters['status']);
        }
        match ($filters['test'] ?? 'exclude') {
            'only' => PaymentFacts::whereTest($query, true),
            'include' => $query,
            default => PaymentFacts::whereTest($query, false),
        };

        return $query;
    }

    private static function iso(mixed $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse((string) $value, 'UTC')->toIso8601String();
    }
}
