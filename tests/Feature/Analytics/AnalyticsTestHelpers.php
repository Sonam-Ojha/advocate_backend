<?php

namespace Tests\Feature\Analytics;

use App\Models\AiRequest;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Phase 17 group D1 fixtures (use with AuthTestHelpers, PracticeTestHelpers, BillingTestHelpers, AdminTestHelpers). */
trait AnalyticsTestHelpers
{
    protected function activity(User $user, string $date, string $platform = 'web'): void
    {
        DB::table('user_activity_days')->insert(['user_id' => $user->id, 'date' => $date, 'platform' => $platform, 'created_at' => now()]);
    }

    protected function stateOf(User $user, string $state): void
    {
        DB::table('advocate_network_profiles')->insert([
            'user_id' => $user->id, 'state' => $state, 'state_key' => mb_strtolower($state), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function verification(User $user, string $status): void
    {
        DB::table('advocate_profiles')->updateOrInsert(['user_id' => $user->id], ['verification_status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A received (or other status) payment row, written directly (the checkout flow is group B's). */
    protected function paymentRow(User $user, SubscriptionPlan $plan, int $amount, string $gateway, string $paidAt, string $status = 'paid', string $currency = 'INR'): int
    {
        return DB::table('payments')->insertGetId([
            'uuid' => (string) Str::uuid(), 'user_id' => $user->id, 'subscription_plan_id' => $plan->id, 'gateway' => $gateway,
            'gateway_order_id' => 'order_'.Str::random(10), 'status' => $status, 'purpose' => 'new', 'base_minor' => $amount,
            'amount_minor' => $amount, 'currency' => $currency, 'plan_snapshot' => json_encode(['name' => $plan->name]),
            'paid_at' => $paidAt, 'created_at' => $paidAt, 'updated_at' => $paidAt,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    protected function aiCall(?User $user, string $provider, ?string $model, int $input, int $output, string $at, array $attributes = []): AiRequest
    {
        return AiRequest::query()->create([
            'user_id' => $user?->id, 'purpose' => 'chat', 'provider' => $provider, 'model' => $model, 'attempt' => 1,
            'status' => 'succeeded', 'input_tokens' => $input, 'output_tokens' => $output, 'total_tokens' => $input + $output,
            'created_at' => $at, ...$attributes,
        ]);
    }
}
