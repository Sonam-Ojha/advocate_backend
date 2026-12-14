<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-advocate counters for the future Super Admin analytics (one row per
 * advocate). Recomputed from the practice tables by
 * App\Services\Practice\AdvocateStatistics after every change and nightly
 * (legalworkspace:refresh-advocate-statistics), so the counts never drift.
 */
#[Fillable([
    'advocate_id', 'cases_total', 'cases_active', 'cases_pending', 'cases_closed', 'cases_archived',
    'clients_total', 'clients_archived', 'clients_with_portal', 'invitations_sent', 'invitations_accepted', 'refreshed_at',
])]
#[Hidden(['id', 'advocate_id'])]
class AdvocateStatistic extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['refreshed_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function advocate(): BelongsTo
    {
        return $this->belongsTo(User::class, 'advocate_id');
    }
}
