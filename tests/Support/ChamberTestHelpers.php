<?php

namespace Tests\Support;

use App\Enums\MembershipRole;
use App\Models\Client;
use App\Models\LegalCase;
use App\Models\Organization;
use App\Models\User;
use App\Services\Chambers\ChamberMembership;

/**
 * Chamber fixtures for Phase 08 tests (use with AuthTestHelpers and
 * PracticeTestHelpers). Every advocate here also owns an independent
 * practice, so isolation between the two is always exercised.
 */
trait ChamberTestHelpers
{
    /** A chamber owned by $owner (created through the service, like the API does). */
    protected function chamberOf(User $owner, string $name = 'Mehta Chambers'): Organization
    {
        return app(ChamberMembership::class)->create($owner, ['name' => $name, 'city' => 'Jaipur']);
    }

    /** A new advocate (with their own practice) who joins $chamber with $role. */
    protected function joinChamber(Organization $chamber, MembershipRole $role = MembershipRole::Advocate, ?User $user = null): User
    {
        $user ??= $this->practiceOwner();
        $user->joinOrganization($chamber, $role, $chamber->owner);

        return $user;
    }

    /** Bearer headers working in $practice (X-Practice). */
    protected function inPractice(User $user, Organization $practice): array
    {
        return $this->bearer($user) + ['X-Practice' => $practice->uuid];
    }

    protected function chamberClient(Organization $chamber, User $advocate, array $attributes = []): Client
    {
        $client = Client::factory()->make($attributes);
        $client->organization_id = $chamber->id;
        $client->advocate_id = $advocate->id;
        $client->save();

        return $client;
    }

    /** @param  array<int, Client>  $clients */
    protected function chamberCase(Organization $chamber, User $advocate, array $clients = [], array $attributes = []): LegalCase
    {
        $case = LegalCase::factory()->make(['next_hearing_date' => null, ...$attributes]);
        $case->organization_id = $chamber->id;
        $case->advocate_id = $advocate->id;
        $case->save();
        $case->clients()->sync(collect($clients)->pluck('id')->all());

        return $case;
    }

    /** The advocate's independent practice. */
    protected function ownPractice(User $advocate): Organization
    {
        return Organization::query()->where('owner_id', $advocate->id)->where('type', 'individual_practice')->firstOrFail();
    }
}
