<?php

namespace Tests\Feature\Practice;

use App\Enums\MembershipRole;
use App\Enums\PlatformRole;
use App\Models\AdvocateStatistic;
use App\Models\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

class ClientManagementTest extends TestCase
{
    use AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_client_endpoints_require_an_advocate(): void
    {
        $this->getJson('/api/v1/clients')->assertUnauthorized();
        $this->postJson('/api/v1/clients', ['name' => 'X'])->assertUnauthorized();

        $client = $this->bearer($this->makeUser(PlatformRole::Client));
        $this->withHeaders($client)->getJson('/api/v1/clients')->assertForbidden();

        $admin = $this->bearer($this->makeUser(PlatformRole::SuperAdmin));
        $this->withHeaders($admin)->getJson('/api/v1/clients')->assertForbidden();
    }

    public function test_advocate_without_a_practice_is_told_so(): void
    {
        $headers = $this->bearer($this->makeUser(PlatformRole::Advocate));

        $this->withHeaders($headers)->getJson('/api/v1/clients')->assertForbidden()->assertJsonPath('code', 'no_practice');
    }

    public function test_advocate_adds_a_client_with_normalized_contact_details(): void
    {
        $advocate = $this->practiceOwner();

        $response = $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/clients', [
            'type' => 'individual',
            'name' => '  Ravi Kumar ',
            'phone' => '98765 43210',
            'email' => 'Ravi@Example.TEST',
            'city' => 'Lucknow',
            'pincode' => '226001',
            'preferred_locale' => 'hi',
            'internal_notes' => 'Referred by a colleague.',
        ])->assertCreated();

        $response
            ->assertJsonPath('data.client.name', 'Ravi Kumar')
            ->assertJsonPath('data.client.phone', '+919876543210')
            ->assertJsonPath('data.client.email', 'ravi@example.test')
            ->assertJsonPath('data.client.preferred_locale', 'hi')
            ->assertJsonPath('data.client.archived', false)
            ->assertJsonPath('data.client.portal.status', 'none')
            ->assertJsonPath('data.client.advocate.name', $advocate->name)
            ->assertJsonPath('data.cases', [])
            ->assertJsonPath('data.invitations', []);

        $this->assertArrayNotHasKey('id', $response->json('data.client'));
        $this->assertDatabaseHas('clients', ['phone' => '+919876543210', 'advocate_id' => $advocate->id]);
        $this->assertSame(1, AdvocateStatistic::where('advocate_id', $advocate->id)->value('clients_total'));
    }

    public function test_client_validation_errors(): void
    {
        $headers = $this->bearer($this->practiceOwner());

        $this->withHeaders($headers)->postJson('/api/v1/clients', [
            'type' => 'robot', 'name' => 'A', 'phone' => '12', 'email' => 'not-an-email', 'pincode' => '12', 'preferred_locale' => 'fr',
        ])->assertUnprocessable()->assertJsonValidationErrors(['type', 'name', 'phone', 'email', 'pincode', 'preferred_locale']);
    }

    public function test_advocate_edits_a_client_and_an_open_invitation_is_revoked_when_contact_changes(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate, ['phone' => '+919811111111']);
        $headers = $this->bearer($advocate);
        $uuid = $client->uuid;

        $this->withHeaders($headers)->postJson("/api/v1/clients/{$uuid}/invitation")->assertCreated();

        $this->withHeaders($headers)->patchJson("/api/v1/clients/{$uuid}", ['phone' => '9822222222', 'city' => 'Pune'])
            ->assertOk()
            ->assertJsonPath('data.client.phone', '+919822222222')
            ->assertJsonPath('data.client.city', 'Pune')
            ->assertJsonPath('data.client.portal.status', 'none')
            ->assertJsonPath('data.invitations.0.status', 'revoked');
    }

    public function test_archive_and_restore(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate);
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson("/api/v1/clients/{$client->uuid}/archive")->assertOk()->assertJsonPath('data.client.archived', true);
        $this->withHeaders($headers)->patchJson("/api/v1/clients/{$client->uuid}", ['city' => 'X'])->assertStatus(409)->assertJsonPath('code', 'client_archived');
        $this->withHeaders($headers)->getJson('/api/v1/clients')->assertJsonPath('data.pagination.total', 0);
        $this->withHeaders($headers)->getJson('/api/v1/clients?state=archived')->assertJsonPath('data.items.0.uuid', $client->uuid);

        $stats = AdvocateStatistic::where('advocate_id', $advocate->id)->first();
        $this->assertSame([0, 1], [$stats->clients_total, $stats->clients_archived]);

        $this->withHeaders($headers)->postJson("/api/v1/clients/{$client->uuid}/restore")->assertOk()->assertJsonPath('data.client.archived', false);
        $this->withHeaders($headers)->getJson('/api/v1/clients')->assertJsonPath('data.pagination.total', 1);
    }

    public function test_search_filters_sorting_and_pagination(): void
    {
        $advocate = $this->practiceOwner();
        $this->clientOf($advocate, ['name' => 'Anita Sharma', 'phone' => '+919800000001', 'email' => 'anita@example.test']);
        $this->clientOf($advocate, ['name' => 'Bharat Singh', 'phone' => '+919800000002', 'email' => 'b.singh@example.test']);
        $this->clientOf($advocate, ['name' => 'Chitra 50% Rao', 'phone' => '+919800000003', 'email' => 'c_rao@example.test']);
        $linked = $this->clientOf($advocate, ['name' => 'Deepak Jain']);
        $linked->forceFill(['user_id' => $this->makeUser(PlatformRole::Client)->id])->save();
        $headers = $this->bearer($advocate);

        $names = fn (string $query) => collect($this->withHeaders($headers)->getJson('/api/v1/clients'.$query)->assertOk()->json('data.items'))->pluck('name')->all();

        $this->assertSame(['Anita Sharma'], $names('?q=ANITA'));
        $this->assertSame(['Bharat Singh'], $names('?q=0000002'));
        $this->assertSame(['Bharat Singh'], $names('?q=b.singh'));
        // LIKE wildcards in the search term are literal.
        $this->assertSame(['Chitra 50% Rao'], $names('?q=50%25'));
        $this->assertSame(['Chitra 50% Rao'], $names('?q=c_r'));
        $this->assertSame(['Deepak Jain'], $names('?portal=linked'));
        $this->assertSame(['Anita Sharma', 'Bharat Singh', 'Chitra 50% Rao'], $names('?portal=none'));

        $page = $this->withHeaders($headers)->getJson('/api/v1/clients?per_page=2&page=2')->assertOk();
        $page->assertJsonPath('data.pagination', ['page' => 2, 'per_page' => 2, 'total' => 4, 'last_page' => 2])
            ->assertJsonPath('data.items.0.name', 'Chitra 50% Rao');

        $this->withHeaders($headers)->getJson('/api/v1/clients?per_page=500')->assertJsonPath('data.pagination.per_page', 50);
    }

    public function test_client_profile_lists_case_history_including_archived_cases(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate);
        $open = $this->caseOf($advocate, [$client], ['title' => 'Open matter']);
        $old = $this->caseOf($advocate, [$client], ['title' => 'Old matter']);
        $old->forceFill(['archived_at' => now()])->save();
        $this->caseOf($advocate, [], ['title' => 'Someone else']);

        $response = $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/clients/{$client->uuid}")->assertOk();

        $this->assertSame(['Open matter', 'Old matter'], collect($response->json('data.cases'))->pluck('title')->all());
        $this->assertSame([false, true], collect($response->json('data.cases'))->pluck('archived')->all());

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/clients')->assertJsonPath('data.items.0.cases_count', 1);
    }

    public function test_advocates_never_see_another_practices_clients(): void
    {
        $mine = $this->practiceOwner();
        $other = $this->practiceOwner();
        $theirs = $this->clientOf($other, ['name' => 'Their client']);
        $this->clientOf($mine, ['name' => 'My client']);
        $headers = $this->bearer($mine);

        $this->assertSame(['My client'], collect($this->withHeaders($headers)->getJson('/api/v1/clients')->json('data.items'))->pluck('name')->all());
        foreach ([
            ['getJson', "/api/v1/clients/{$theirs->uuid}"],
            ['patchJson', "/api/v1/clients/{$theirs->uuid}"],
            ['postJson', "/api/v1/clients/{$theirs->uuid}/archive"],
            ['postJson', "/api/v1/clients/{$theirs->uuid}/restore"],
            ['postJson', "/api/v1/clients/{$theirs->uuid}/invitation"],
            ['deleteJson', "/api/v1/clients/{$theirs->uuid}/invitation"],
        ] as [$method, $url]) {
            $this->withHeaders($headers)->{$method}($url, ['city' => 'X'])->assertNotFound();
        }
        $this->assertNull($theirs->fresh()->archived_at);
        $this->assertSame(0, $theirs->invitations()->count());
    }

    public function test_practice_members_see_only_their_own_clients_while_owners_and_admins_see_all(): void
    {
        $owner = $this->practiceOwner();
        $member = $this->practiceMember($owner);
        $admin = $this->practiceMember($owner, MembershipRole::Admin);
        $ownersClient = $this->clientOf($owner, ['name' => 'Owner client']);
        $this->clientOf($member, ['name' => 'Member client']);

        $names = fn ($user) => collect($this->withHeaders($this->bearer($user))->getJson('/api/v1/clients')->json('data.items'))->pluck('name')->sort()->values()->all();

        $this->assertSame(['Member client'], $names($member));
        $this->assertSame(['Member client', 'Owner client'], $names($owner));
        $this->assertSame(['Member client', 'Owner client'], $names($admin));
        $this->withHeaders($this->bearer($member))->getJson("/api/v1/clients/{$ownersClient->uuid}")->assertNotFound();
    }

    public function test_internal_ids_are_never_exposed(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate);

        $json = $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/clients/{$client->uuid}")->assertOk()->json('data.client');
        foreach (['id', 'organization_id', 'advocate_id', 'user_id'] as $key) {
            $this->assertArrayNotHasKey($key, $json);
        }
        $this->assertInstanceOf(Client::class, $client);
    }
}
