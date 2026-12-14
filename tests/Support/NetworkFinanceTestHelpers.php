<?php

namespace Tests\Support;

use App\Models\AdvocateConnection;
use App\Models\Client;
use App\Models\LegalCase;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Phase 13 test helpers: network profiles, connections, referrals, client
 * fees and payments, always through the API (so the rules under test run).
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

    /**
     * Creates a fee through the API and returns its uuid.
     *
     * @param  array<string, mixed>  $data
     */
    protected function fee(User $advocate, Client $client, array $data = [], ?LegalCase $case = null): string
    {
        return (string) $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/finance/fees', [
            'client' => $client->uuid,
            'case' => $case?->uuid,
            'title' => 'Professional fee',
            'fee_type' => 'fixed',
            'items' => [['description' => 'Drafting and filing', 'rate_minor' => 1000000]],
            'issue' => true,
            ...$data,
        ])->assertCreated()->json('data.uuid');
    }

    /** @param  array<string, mixed>  $data */
    protected function pay(User $advocate, array $data): TestResponse
    {
        return $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/finance/payments', [
            'request_id' => (string) Str::uuid(),
            'method' => 'upi',
            'paid_on' => now('Asia/Kolkata')->toDateString(),
            ...$data,
        ]);
    }

    /** @param  array<string, mixed>  $data */
    protected function entry(User $advocate, array $data = []): TestResponse
    {
        return $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/finance/entries', [
            'direction' => 'expense',
            'category' => 'court_fees',
            'entry_date' => now('Asia/Kolkata')->toDateString(),
            'amount_minor' => 50000,
            'description' => 'Court fee stamps',
            ...$data,
        ]);
    }
}
