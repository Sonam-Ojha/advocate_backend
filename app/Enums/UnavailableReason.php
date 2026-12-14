<?php

namespace App\Enums;

/**
 * Why a dashboard widget or quick action cannot be used right now (Phase 15, D3/D4). The server
 * decides; the clients only hide or disable the item and explain the reason.
 */
enum UnavailableReason: string
{
    /** The advocate has no practice yet (nothing to create the record in). */
    case NoPractice = 'no_practice';
    /** The member's role in the selected practice lacks the permission (ChamberPermission) or the account lacks it. */
    case Permission = 'permission';
    /** The subscription is read-only or the plan does not include the feature (PlanFeature). */
    case Subscription = 'subscription';
    /** The module is switched off for this person (FeatureGate, Phase 16: global setting, overrides, verification). */
    case FeatureOff = 'feature_off';
}
