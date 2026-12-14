<?php

namespace Tests\Feature\Billing\Phase17;

use App\Enums\SubscriptionSource;
use App\Models\BillingSetting;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Billing\Subscriptions;
use App\Services\Billing\SubscriptionTransitions;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Phase 17 group A fixtures (use with AuthTestHelpers, PracticeTestHelpers, BillingTestHelpers, AdminTestHelpers). */
trait Phase17BillingHelpers
{
    /** A paid period bought through the single activation path (pinned to the plan's current version). */
    protected function activatePlan(User $user, SubscriptionPlan $plan, ?CarbonInterface $endsAt = null, SubscriptionSource $source = SubscriptionSource::Payment): Subscription
    {
        return app(Subscriptions::class)->activate($user, $plan, $source, null, $endsAt);
    }

    /** @param  array<string, mixed>  $values */
    protected function billingSettings(array $values): BillingSetting
    {
        $row = BillingSetting::query()->first() ?? new BillingSetting;
        $row->forceFill($values)->save();

        return $row;
    }

    /** @return array<string, int|bool> */
    protected function runTransitions(?string $at = null): array
    {
        return app(SubscriptionTransitions::class)->run($at === null ? null : CarbonImmutable::parse($at));
    }

    protected function access(User $user): array
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders($this->bearer($user))->getJson('/api/v1/billing/subscription')->assertOk()->json('data.access');
    }
}
