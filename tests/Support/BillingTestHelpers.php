<?php

namespace Tests\Support;

use App\Enums\BillingCycle;
use App\Enums\PlanFeature;
use App\Enums\PlatformRole;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Billing\Gateways\MockGateway;
use Carbon\CarbonInterface;

/**
 * Billing fixtures for Phase 11 tests (use with AuthTestHelpers and
 * PracticeTestHelpers). Enforcement is off by default, exactly like a
 * fresh installation: a test turns it on with enforceSubscriptions().
 */
trait BillingTestHelpers
{
    protected function enforceSubscriptions(bool $trial = true, int $trialDays = 14, int $graceDays = 3): void
    {
        config([
            'legalworkspace.subscriptions.enforcement' => true,
            'legalworkspace.subscriptions.trial.enabled' => $trial,
            'legalworkspace.subscriptions.trial.days' => $trialDays,
            'legalworkspace.subscriptions.grace_days' => $graceDays,
            'legalworkspace.subscriptions.reminder_days' => [7, 3, 1],
            'legalworkspace.subscriptions.timezone' => 'Asia/Kolkata',
        ]);
    }

    protected function useMockGateway(): void
    {
        config(['legalworkspace.subscriptions.gateway' => 'mock']);
    }

    protected function superAdmin(): User
    {
        return $this->makeUser(PlatformRole::SuperAdmin);
    }

    /** @param  array<string, mixed>  $attributes */
    protected function billingPlan(array $attributes = []): SubscriptionPlan
    {
        static $n = 0;
        $n++;

        return SubscriptionPlan::query()->create([
            'code' => "plan-{$n}-".bin2hex(random_bytes(3)),
            'name' => 'Professional',
            'billing_cycle' => BillingCycle::Monthly,
            'duration_months' => 1,
            'price_minor' => 99900,
            'currency' => 'INR',
            'discount_percent' => 0,
            'features' => PlanFeature::values(),
            'limits' => null,
            'is_active' => true,
            'sort_order' => $n,
            ...$attributes,
        ]);
    }

    protected function subscribe(User $user, ?SubscriptionPlan $plan = null, ?CarbonInterface $endsAt = null): Subscription
    {
        $plan ??= $this->billingPlan();

        return Subscription::query()->updateOrCreate(['user_id' => $user->id], [
            'subscription_plan_id' => $plan->id,
            'status' => SubscriptionStatus::Active,
            'source' => SubscriptionSource::Manual,
            'started_at' => now()->subMonth(),
            'current_period_start' => now()->subMonth(),
            'ends_at' => ($endsAt ?? now()->addMonth())->copy()->utc(),
        ]);
    }

    protected function trial(User $user, CarbonInterface $endsAt): Subscription
    {
        return Subscription::query()->updateOrCreate(['user_id' => $user->id], [
            'subscription_plan_id' => null,
            'status' => SubscriptionStatus::Trial,
            'source' => SubscriptionSource::Trial,
            'started_at' => now()->subDays(14),
            'current_period_start' => now()->subDays(14),
            'ends_at' => $endsAt->copy()->utc(),
            'trial_started_at' => now()->subDays(14),
        ]);
    }

    /** Posts a signed sandbox webhook for the payment, like the mock gateway would. */
    protected function mockWebhook(Payment $payment, bool $success = true, ?string $eventId = null, ?string $body = null)
    {
        $gateway = app(MockGateway::class);
        $body ??= $gateway->eventBody($payment, $success, $eventId);

        return $this->call('POST', '/api/v1/billing/webhooks/mock', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_MOCK_SIGNATURE' => $gateway->sign($body),
        ], $body);
    }

    /** Starts a checkout for the advocate and returns the payment row. */
    protected function checkout(User $advocate, SubscriptionPlan $plan): Payment
    {
        $uuid = $this->withHeaders($this->bearer($advocate))
            ->postJson('/api/v1/billing/checkout', ['plan' => $plan->uuid])
            ->assertCreated()->json('data.payment.uuid');

        return Payment::query()->where('uuid', $uuid)->sole();
    }
}
