<?php

namespace App\Services\Network;

use App\Enums\AdvocateVerificationStatus;
use App\Enums\ConnectionStatus;
use App\Enums\ProfileItemKind;
use App\Models\AdvocateConnection;
use App\Models\User;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;

/**
 * Advocate search (Phase 13): active advocates who listed their profile, by
 * name, city, state, court, practice area, availability and verification.
 * Portable SQL only (SQLite and MySQL): lower-case key columns and LIKE.
 */
class NetworkDirectory
{
    public function __construct(private readonly NetworkProfiles $profiles) {}

    /**
     * @param  array<string, mixed>  $filters  validated: q, city, state, court, practice_area, availability, verified, connected
     * @return Builder<User>
     */
    public function search(User $viewer, array $filters): Builder
    {
        $query = $this->profiles->advocates()
            ->where('users.id', '!=', $viewer->id)
            ->with(['networkProfile.items', 'advocateProfile'])
            ->whereHas('networkProfile', function (Builder $p) use ($filters) {
                $p->where('is_listed', true);
                if (($city = $this->profiles->key($filters['city'] ?? null)) !== null) {
                    $p->whereRaw("city_key LIKE ? ESCAPE '!'", [Like::pattern($city)]);
                }
                if (($state = $this->profiles->key($filters['state'] ?? null)) !== null) {
                    $p->whereRaw("state_key LIKE ? ESCAPE '!'", [Like::pattern($state)]);
                }
                if (! empty($filters['availability'])) {
                    $p->where('availability', $filters['availability']);
                }
                if (! empty($filters['practice_area'])) {
                    $p->whereHas('items', fn (Builder $i) => $i->where('kind', ProfileItemKind::PracticeArea->value)
                        ->where('lookup_key', $filters['practice_area']));
                }
                if (($court = $this->profiles->key($filters['court'] ?? null)) !== null) {
                    $p->whereHas('items', fn (Builder $i) => $i->where('kind', ProfileItemKind::Court->value)
                        ->whereRaw("lookup_key LIKE ? ESCAPE '!'", [Like::pattern($court)]));
                }
            });

        if (($term = trim((string) ($filters['q'] ?? ''))) !== '') {
            $pattern = Like::pattern($term);
            $query->where(fn (Builder $w) => $w
                ->whereRaw("LOWER(users.name) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('networkProfile', fn (Builder $p) => $p->whereRaw("LOWER(headline) LIKE ? ESCAPE '!'", [$pattern])));
        }
        if (! empty($filters['verified'])) {
            $query->whereHas('advocateProfile', fn (Builder $a) => $a->where('verification_status', AdvocateVerificationStatus::Verified->value));
        }
        if (! empty($filters['connected'])) {
            $query->whereIn('users.id', $this->connectedIds($viewer));
        }

        return $query->orderBy('users.name')->orderBy('users.id');
    }

    /** @return array<int, int> */
    public function connectedIds(User $viewer): array
    {
        return AdvocateConnection::query()->where('status', ConnectionStatus::Accepted->value)
            ->where(fn (Builder $q) => $q->where('requester_id', $viewer->id)->orWhere('addressee_id', $viewer->id))
            ->get(['requester_id', 'addressee_id'])
            ->map(fn ($row) => $row->otherId($viewer->id))->all();
    }
}
