<?php

namespace App\Services\Hearings;

use App\Models\Hearing;
use App\Models\User;
use App\Services\Practice\ClientPortalAccess;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Hearing data permissions follow the case: an advocate sees the hearings
 * of the cases PracticeAccess lets them open; a client sees the hearings of
 * the cases ClientPortalAccess links to their account (never the private
 * notes). Out of scope = 404.
 */
class HearingAccess
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly ClientPortalAccess $portal,
    ) {}

    /** @return Builder<Hearing> */
    public function hearings(PracticeContext $context): Builder
    {
        return Hearing::query()
            ->where('hearings.organization_id', $context->organization->id)
            ->whereIn('hearings.case_id', $this->practice->cases($context)->select('cases.id'));
    }

    public function find(PracticeContext $context, string $uuid): Hearing
    {
        return $this->hearings($context)->where('hearings.uuid', $uuid)->firstOrFail();
    }

    /** @return Builder<Hearing> */
    public function forClient(User $user): Builder
    {
        return Hearing::query()->whereIn('hearings.case_id', $this->portal->cases($user)->select('cases.id'));
    }
}
