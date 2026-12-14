<?php

namespace App\Services\Billing;

use App\Enums\BillingAuditType;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\User;
use App\Support\Api\ApiAbort;
use Illuminate\Support\Facades\DB;

/**
 * Unpaid payment attempts (Phase 17 D8): the advocate cancels one (then retries with a new payment and a new
 * request_id), and the scheduler closes attempts left `created` for a day (`abandoned`). Either way the coupon place is
 * given back. A gateway success that still arrives later is honoured by PaymentWebhooks (the money was taken).
 */
class PaymentAttempts
{
    public function __construct(
        private readonly CouponEngine $coupons,
        private readonly BillingAuditLog $audit,
    ) {}

    public function cancel(Payment $payment, User $actor): Payment
    {
        return DB::transaction(function () use ($payment, $actor) {
            /** @var Payment $locked */
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if (! $locked->status->isOpen()) {
                ApiAbort::with(__('payments_admin.errors.payment_not_cancellable'), 'payment_not_cancellable', 422);
            }
            $locked->forceFill(['status' => PaymentStatus::Cancelled, 'cancelled_at' => now(), 'failure_code' => 'cancelled'])->save();
            $this->coupons->release($locked, 'cancelled');
            $this->audit->record(BillingAuditType::PaymentCancelled, $locked->user, $actor, ['payment' => $locked->uuid]);

            return $locked;
        });
    }

    /** Attempts still `created` after a day become failed / `abandoned` (Phase 11 behaviour) and release their coupon. */
    public function closeAbandoned(): int
    {
        $closed = 0;
        Payment::query()->with('user')->where('status', PaymentStatus::Created)->where('created_at', '<', now()->subDay())
            ->chunkById(200, function ($payments) use (&$closed) {
                foreach ($payments as $payment) {
                    DB::transaction(function () use ($payment, &$closed) {
                        $updated = Payment::query()->whereKey($payment->id)->where('status', PaymentStatus::Created->value)
                            ->update(['status' => PaymentStatus::Failed->value, 'failure_code' => 'abandoned', 'failed_at' => now(), 'updated_at' => now()]);
                        if ($updated > 0) {
                            $this->coupons->release($payment, 'abandoned');
                            $closed++;
                        }
                    });
                }
            });

        return $closed;
    }
}
