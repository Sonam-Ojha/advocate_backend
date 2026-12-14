<?php

namespace App\Services\Billing;

use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;

/**
 * The one place group B reads plan prices (Phase 17 D1, D8): group A's plan version API. Checkout, coupon quotes and the
 * advocate's quote endpoint go through here, so a change to how plans are priced is made in one place.
 *
 *  - preview(): SubscriptionChanges::preview() — kind (new | renewal | upgrade | downgrade), the version bought now
 *    (SubscriptionPlan::currentVersion()), the upgrade proration credit and PlanCatalog::purchaseRefusal();
 *  - quote(): PlanCatalog::quote() with the coupon discount as the extra discount and the credit.
 */
class PaymentPricing
{
    public function __construct(
        private readonly SubscriptionChanges $changes,
        private readonly PlanCatalog $catalog,
    ) {}

    /** @return array{kind: string, version: SubscriptionPlanVersion, credit_minor: int, refusal: ?string, is_free: bool} */
    public function preview(User $user, SubscriptionPlan $plan): array
    {
        $preview = $this->changes->preview($user, $plan);

        return [
            'kind' => $preview['kind'],
            'version' => $preview['version'],
            // Only an upgrade is paid with a credit (it replaces the running period at once).
            'credit_minor' => $preview['kind'] === 'upgrade' ? (int) $preview['credit_minor'] : 0,
            'refusal' => $preview['refusal'],
            'is_free' => (bool) $preview['is_free'],
        ];
    }

    /** What the coupon is calculated on: the version's price after its own discounts, before credit and tax. */
    public function couponBase(SubscriptionPlanVersion $version): int
    {
        return $version->netMinor();
    }

    /** @return array{base_minor: int, discount_minor: int, extra_discount_minor: int, credit_minor: int, net_minor: int, tax_minor: int, payable_minor: int, currency: string} */
    public function quote(SubscriptionPlanVersion $version, int $creditMinor = 0, int $couponMinor = 0): array
    {
        return $this->catalog->quote($version, $creditMinor, $couponMinor);
    }
}
