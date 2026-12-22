<?php

namespace Tests\Support;

use App\Models\AdvocateConnection;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * Phase 13 test helpers: network profiles, connections and referrals,
 * always through the API (so the rules under test run).
 * Use together with AuthTestHelpers and PracticeTestHelpers.
 */
trait NetworkFinanceTestHelpers
{
    /** Lists $advocate in the directory (city, state and one practice area are required). */
    protected function listProfile(User $advocate, array $attributes = []): void
    {
        $this->withHeaders($this->bearer($advocate))->patchJson('/api/v1/network/profile', [
            'is_listed' => true,
            'city' => 'Lucknow',
            'state' => 'Uttar Pradesh',
            'practice_areas' => ['civil'],
            ...$attributes,
        ])->assertOk();
    }

    protected function markVerified(User $advocate): void
    {
        $profile = $advocate->advocateProfile()->firstOrNew([]);
        $profile->forceFill(['user_id' => $advocate->id, 'verification_status' => 'verified'])->save();
    }

    /** $from asks, $to accepts. Returns the connection uuid. */
    protected function connect(User $from, User $to): string
    {
        $uuid = (string) $this->withHeaders($this->bearer($from))
            ->postJson('/api/v1/network/connections', ['advocate' => $to->uuid])->assertCreated()->json('data.uuid');
        $this->withHeaders($this->bearer($to))->postJson("/api/v1/network/connections/{$uuid}/accept")->assertOk();

        return $uuid;
    }

    protected function connectionBetween(User $a, User $b): ?AdvocateConnection
    {
        return AdvocateConnection::query()->where('pair_key', AdvocateConnection::pairKey($a->id, $b->id))->first();
    }

    /** @param  array<string, mixed>  $data */
    protected function refer(User $from, User $to, array $data = []): TestResponse
    {
        return $this->withHeaders($this->bearer($from))->post('/api/v1/referrals', [
            'advocate' => $to->uuid,
            'title' => 'Property dispute in Kanpur',
            'case_type' => 'civil',
            'court' => 'District Court, Kanpur',
            'description' => 'The client needs an advocate in Kanpur for a partition suit.',
            'consent_confirmed' => '1',
            ...$data,
        ], ['Accept' => 'application/json']);
    }
}
