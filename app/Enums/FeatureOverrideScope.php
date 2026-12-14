<?php

namespace App\Enums;

/** Who a feature override applies to (Phase 16, D5). Precedence: user, then role, then plan. */
enum FeatureOverrideScope: string
{
    case User = 'user';
    case Role = 'role';
    case Plan = 'plan';
}
