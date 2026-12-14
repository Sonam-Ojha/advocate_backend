<?php

namespace App\Services\Search\Providers;

use App\Models\User;
use App\Services\Network\NetworkDirectory;
use App\Services\Preferences\Capabilities;
use App\Services\Search\BaseProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Advocate directory (NetworkDirectory: active advocates who listed their profile, never oneself). */
class AdvocateSearch extends BaseProvider
{
    public function __construct(private readonly NetworkDirectory $directory) {}

    public function type(): string
    {
        return 'advocates';
    }

    public function available(Capabilities $can): bool
    {
        return $can->feature('network');
    }

    public function query(Capabilities $can, string $term): Builder
    {
        return $this->directory->search($can->user, ['q' => $term]);
    }

    public function item(Model $row, Capabilities $can): array
    {
        /** @var User $row */
        $profile = $row->networkProfile;

        return $this->make($row->uuid, (string) $row->name, $profile?->headline, [
            'city' => $profile?->city,
            'state' => $profile?->state,
            'availability' => $profile?->availability?->value,
            // The badge only from a reviewed profile (advocate_profiles.verification_status).
            'verified' => $row->advocateProfile?->verification_status?->value === 'verified',
        ], ['type' => 'advocate', 'advocate' => $row->uuid]);
    }
}
