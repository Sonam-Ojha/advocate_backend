<?php

namespace App\Enums;

/** One entry of the feature control history (Phase 16, D5). */
enum FeatureChangeType: string
{
    case Setting = 'setting';
    case OverrideAdded = 'override_added';
    case OverrideUpdated = 'override_updated';
    case OverrideRemoved = 'override_removed';
}
