<?php

namespace App\Services\Practice;

use App\Models\LegalCase;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Client-side data permissions: a client user sees a case only when one of
 * the case's clients is linked to their account (clients.user_id) and
 * neither that client record nor the case is archived. Clients never see
 * private notes, advocate-only timeline entries, priority, internal notes
 * or the other clients on the case.
 */
class ClientPortalAccess
{
    /** @return Builder<LegalCase> */
    public function cases(User $user): Builder
    {
        return LegalCase::query()
            ->whereNull('cases.archived_at')
            ->whereHas('clients', fn (Builder $q) => $q
                ->where('clients.user_id', $user->id)
                ->whereNull('clients.archived_at'));
    }

    public function findCase(User $user, string $uuid): LegalCase
    {
        return $this->cases($user)->where('cases.uuid', $uuid)->firstOrFail();
    }
}
