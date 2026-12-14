<?php

namespace Tests\Support;

use App\Enums\MembershipRole;
use App\Enums\PlatformRole;
use App\Models\Client;
use App\Models\Hearing;
use App\Models\LegalCase;
use App\Models\Organization;
use App\Models\User;
use App\Services\Admin\AdminAccess;

/**
 * Practice fixtures for Phase 05 tests (use together with AuthTestHelpers).
 */
trait PracticeTestHelpers
{
    /** Bearer headers for a user (forgets cached guards so users can switch). */
    protected function bearer(User $user): array
    {
        $this->app['auth']->forgetGuards();
        // withHeaders() persists between requests: a practice chosen earlier (Phase 08) or an admin web session must not leak.
        unset($this->defaultHeaders['X-Practice'], $this->defaultHeaders['Origin'], $this->defaultHeaders['Referer'],
            $this->defaultHeaders['Authorization'], $this->defaultHeaders['X-CSRF-TOKEN']);
        app(AdminAccess::class)->forget();

        // Phase 16: the Super Admin console accepts only a web cookie session (never a token), so admins sign in that way.
        if ($user->hasRole(PlatformRole::SuperAdmin->value)) {
            return $this->adminWeb($user);
        }

        return ['Authorization' => 'Bearer '.$user->createToken('test', ['*'], now()->addDay())->plainTextToken];
    }

    /**
     * Headers of a web cookie session for an admin (Phase 16). `$adminSession` also sets the separate admin flag that accounts
     * with an advocate / client role get from /auth/admin/login.
     *
     * @return array<string, string>
     */
    protected function adminWeb(User $user, bool $adminSession = true): array
    {
        $this->app['auth']->forgetGuards();
        // A fresh session per signed-in admin (the test session store lives across requests).
        $this->flushSession();
        $this->actingAs($user->fresh(), 'web');
        $token = bin2hex(random_bytes(20));
        $this->withSession(array_filter([
            '_token' => $token,
            'admin_session' => $adminSession ? ['user' => $user->uuid, 'last' => now()->getTimestamp()] : null,
            'admin_reauth_at' => $adminSession ? now()->getTimestamp() : null,
        ]));
        $origin = property_exists($this, 'webOrigin') ? $this->webOrigin : 'http://localhost:5173';

        return ['Origin' => $origin, 'Referer' => $origin.'/', 'X-CSRF-TOKEN' => $token];
    }

    /** An advocate who owns a new practice. */
    protected function practiceOwner(array $attributes = []): User
    {
        $advocate = $this->makeUser(PlatformRole::Advocate, $attributes);
        $organization = Organization::factory()->create(['name' => $advocate->name, 'owner_id' => $advocate->id]);
        $advocate->joinOrganization($organization, MembershipRole::Owner);

        return $advocate;
    }

    /** Another advocate joining $owner's practice with the given membership role. */
    protected function practiceMember(User $owner, MembershipRole $role = MembershipRole::Advocate): User
    {
        $member = $this->makeUser(PlatformRole::Advocate);
        $member->joinOrganization($this->practiceOf($owner), $role);

        return $member;
    }

    protected function practiceOf(User $advocate): Organization
    {
        return $advocate->organizations()->firstOrFail();
    }

    protected function clientOf(User $advocate, array $attributes = []): Client
    {
        $client = Client::factory()->make($attributes);
        $client->organization_id = $this->practiceOf($advocate)->id;
        $client->advocate_id = $advocate->id;
        $client->save();

        return $client;
    }

    /**
     * @param  array<int, Client>  $clients
     */
    protected function caseOf(User $advocate, array $clients = [], array $attributes = []): LegalCase
    {
        $case = LegalCase::factory()->make($attributes);
        $case->organization_id = $this->practiceOf($advocate)->id;
        $case->advocate_id = $advocate->id;
        $case->save();
        $case->clients()->sync(collect($clients)->pluck('id')->all());

        // next_hearing_date is a cache of the hearings list (Phase 07): keep test data consistent.
        if ($case->next_hearing_date !== null) {
            Hearing::factory()->create([
                'organization_id' => $case->organization_id,
                'case_id' => $case->id,
                'hearing_date' => $case->next_hearing_date->toDateString(),
                'court_name' => $case->court_name,
            ]);
        }

        return $case;
    }
}
