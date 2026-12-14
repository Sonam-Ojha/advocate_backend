<?php

namespace Tests\Feature\BusinessMetrics;

use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Phase 17 group D2 fixtures (use with AuthTestHelpers, PracticeTestHelpers, BillingTestHelpers, AdminTestHelpers). Payments,
 * invoices, refunds and lifecycle events are written directly: checkout, refunds and the lifecycle belong to groups A and B.
 */
trait BusinessMetricsTestHelpers
{
    /**
     * A payment row. Defaults: received (`paid`) through `razorpay`, purpose `new`, no discount or tax, INR.
     *
     * @param  array<string, mixed>  $attributes  payment columns, plus `snapshot` (merged into the plan snapshot)
     */
    protected function pay(User $user, SubscriptionPlan $plan, int $amount, string $at, array $attributes = []): int
    {
        $snapshot = ['code' => $plan->code, 'name' => $plan->name, 'billing_cycle' => $plan->billing_cycle->value,
            'duration_months' => $plan->duration_months, ...($attributes['snapshot'] ?? [])];
        unset($attributes['snapshot']);
        $status = $attributes['status'] ?? 'paid';
        $received = in_array($status, ['paid', 'refunded', 'partially_refunded'], true);

        return DB::table('payments')->insertGetId([
            'uuid' => (string) Str::uuid(), 'user_id' => $user->id, 'subscription_plan_id' => $plan->id, 'gateway' => 'razorpay',
            'gateway_order_id' => 'order_'.Str::random(12), 'status' => $status, 'purpose' => 'new',
            'base_minor' => $amount, 'discount_minor' => 0, 'tax_minor' => 0, 'amount_minor' => $amount, 'currency' => 'INR',
            'plan_snapshot' => json_encode($snapshot), 'paid_at' => $received ? $at : null, 'failed_at' => $status === 'failed' ? $at : null,
            'created_at' => $at, 'updated_at' => $at, ...$attributes,
        ]);
    }

    /** The invoice of a payment covering $start … $end (the bought term). */
    protected function invoice(int $paymentId, string $start, string $end): void
    {
        $p = DB::table('payments')->where('id', $paymentId)->first();
        DB::table('invoices')->insert([
            'uuid' => (string) Str::uuid(), 'number' => 'TEST-'.$paymentId, 'user_id' => $p->user_id, 'payment_id' => $paymentId,
            'billed_name' => 'Test', 'plan_name' => 'Plan', 'billing_cycle' => 'monthly', 'base_minor' => $p->base_minor,
            'discount_minor' => $p->discount_minor, 'tax_minor' => $p->tax_minor, 'amount_minor' => $p->amount_minor, 'currency' => $p->currency,
            'period_start' => $start, 'period_end' => $end, 'issued_at' => $p->paid_at ?? $start, 'created_at' => $start, 'updated_at' => $start,
        ]);
    }

    /** A paid term: payment + invoice. */
    protected function paidTerm(User $user, SubscriptionPlan $plan, int $amount, string $start, string $end, array $attributes = []): int
    {
        $id = $this->pay($user, $plan, $amount, $start, $attributes);
        $this->invoice($id, $start, $end);

        return $id;
    }

    /** Makes sure a refunds table exists (group B's when it has landed; a minimal stand-in before). */
    protected function ensureRefundsTable(): void
    {
        if (Schema::hasTable('payment_refunds')) {
            return;
        }
        Schema::create('payment_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id');
            $table->unsignedBigInteger('amount_minor');
            $table->string('status', 20);
            $table->timestamp('succeeded_at')->nullable();
            $table->timestamps();
        });
    }

    /** A refund row, written with whichever columns the refunds table has. */
    protected function refund(int $paymentId, int $amount, string $status, ?string $at): void
    {
        $this->ensureRefundsTable();
        $p = DB::table('payments')->where('id', $paymentId)->first();
        $candidate = [
            'uuid' => (string) Str::uuid(), 'payment_id' => $paymentId, 'user_id' => $p->user_id, 'amount_minor' => $amount,
            'currency' => $p->currency, 'status' => $status, 'type' => $amount >= (int) $p->amount_minor ? 'full' : 'partial', 'reason' => 'Test refund', 'gateway' => $p->gateway,
            'gateway_refund_id' => 'rfnd_'.Str::random(10), 'succeeded_at' => $status === 'succeeded' ? $at : null,
            'requested_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ];
        $columns = Schema::getColumnListing('payment_refunds');
        DB::table('payment_refunds')->insert(array_intersect_key($candidate, array_flip($columns)));
    }

    /** A lifecycle history row (group A's table). */
    protected function event(User $user, ?string $from, string $to, string $reason, string $at): void
    {
        $subscription = DB::table('subscriptions')->where('user_id', $user->id)->first();
        $subscriptionId = $subscription?->id ?? DB::table('subscriptions')->insertGetId([
            'uuid' => (string) Str::uuid(), 'user_id' => $user->id, 'status' => $to, 'source' => 'payment', 'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('subscription_events')->insert([
            'uuid' => (string) Str::uuid(), 'subscription_id' => $subscriptionId, 'user_id' => $user->id, 'from_status' => $from,
            'to_status' => $to, 'reason' => $reason, 'actor_type' => 'system', 'created_at' => $at,
        ]);
    }
}
