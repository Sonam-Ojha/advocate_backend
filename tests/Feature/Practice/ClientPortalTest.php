<?php

namespace Tests\Feature\Practice;

use App\Enums\PlatformRole;
use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

class ClientPortalTest extends TestCase
{
    use AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    private function linkedClient(User $advocate, User $user, array $attributes = []): Client
    {
        $client = $this->clientOf($advocate, $attributes);
        $client->forceFill(['user_id' => $user->id])->save();

        return $client;
    }

    public function test_portal_requires_the_client_role(): void
    {
        $this->getJson('/api/v1/my/cases')->assertUnauthorized();
        $this->withHeaders($this->bearer($this->practiceOwner()))->getJson('/api/v1/my/cases')->assertForbidden();
    }

    public function test_client_sees_only_their_own_active_cases_across_practices(): void
    {
        $user = $this->makeUser(PlatformRole::Client);
        $first = $this->practiceOwner(['name' => 'Asha Verma']);
        $second = $this->practiceOwner(['name' => 'Vikram Rao']);
        $mine = $this->linkedClient($first, $user);
        $alsoMine = $this->linkedClient($second, $user);
        $notMine = $this->clientOf($first);

        $this->caseOf($first, [$mine], ['title' => 'Mine one', 'next_hearing_date' => '2026-12-20']);
        $this->caseOf($second, [$alsoMine], ['title' => 'Mine two', 'next_hearing_date' => '2026-12-10']);
        $this->caseOf($first, [$notMine], ['title' => 'Not mine']);
        $this->caseOf($first, [$mine], ['title' => 'Archived'])->forceFill(['archived_at' => now()])->save();

        $items = $this->withHeaders($this->bearer($user))->getJson('/api/v1/my/cases')->assertOk()->json('data.items');

        $this->assertSame(['Mine two', 'Mine one'], array_column($items, 'title'));
        $this->assertSame('Vikram Rao', $items[0]['advocate']['name']);
        foreach (['priority', 'description', 'clients', 'id', 'organization_id', 'advocate_id'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $items[0]);
        }
    }

    public function test_archived_client_record_loses_portal_access(): void
    {
        $user = $this->makeUser(PlatformRole::Client);
        $advocate = $this->practiceOwner();
        $client = $this->linkedClient($advocate, $user);
        $case = $this->caseOf($advocate, [$client]);
        $headers = $this->bearer($user);

        $this->withHeaders($headers)->getJson("/api/v1/my/cases/{$case->uuid}")->assertOk();
        $client->forceFill(['archived_at' => now()])->save();
        $this->withHeaders($headers)->getJson("/api/v1/my/cases/{$case->uuid}")->assertNotFound();
        $this->withHeaders($headers)->getJson('/api/v1/my/cases')->assertJsonPath('data.pagination.total', 0);
    }

    public function test_case_detail_shows_only_client_visible_notes_and_timeline(): void
    {
        $user = $this->makeUser(PlatformRole::Client);
        $advocate = $this->practiceOwner();
        $client = $this->linkedClient($advocate, $user);
        $case = $this->caseOf($advocate, [$client], ['status' => 'active']);
        $advocateHeaders = $this->bearer($advocate);
        $this->withHeaders($advocateHeaders)->postJson("/api/v1/cases/{$case->uuid}/notes", ['body' => 'Weak witness — settle?', 'visibility' => 'private'])->assertCreated();
        $this->withHeaders($advocateHeaders)->postJson("/api/v1/cases/{$case->uuid}/notes", ['body' => 'Hearing moved to 2nd floor.', 'visibility' => 'client'])->assertCreated();
        $this->withHeaders($advocateHeaders)->postJson("/api/v1/cases/{$case->uuid}/timeline", ['title' => 'Evidence filed', 'occurred_on' => '2026-11-01', 'client_visible' => true])->assertCreated();
        $this->withHeaders($advocateHeaders)->postJson("/api/v1/cases/{$case->uuid}/timeline", ['title' => 'Internal call', 'occurred_on' => '2026-11-02', 'client_visible' => false])->assertCreated();
        $this->withHeaders($advocateHeaders)->patchJson("/api/v1/cases/{$case->uuid}", ['priority' => 'urgent', 'status' => 'pending'])->assertOk();

        $response = $this->withHeaders($this->bearer($user))->getJson("/api/v1/my/cases/{$case->uuid}")->assertOk();

        $this->assertSame(['Hearing moved to 2nd floor.'], array_column($response->json('data.notes'), 'body'));
        $timeline = collect($response->json('data.timeline'));
        $this->assertContains('Evidence filed', $timeline->pluck('title')->all());
        $this->assertNotContains('Internal call', $timeline->pluck('title')->all());
        $this->assertContains('status_changed', $timeline->pluck('type')->all());
        $this->assertNotContains('priority_changed', $timeline->pluck('type')->all());
        $this->assertArrayNotHasKey('client_visible', $timeline->first());
        $this->assertArrayNotHasKey('priority', $response->json('data.case'));
    }

    public function test_client_dashboard_names_the_responsible_advocate_before_any_case(): void
    {
        $user = $this->makeUser(PlatformRole::Client);
        $advocate = $this->practiceOwner(['name' => 'Paridhi Ojha', 'phone' => '+919700000002']);
        $this->linkedClient($advocate, $user);

        $widgets = $this->withHeaders($this->bearer($user))->getJson('/api/v1/dashboard/client')->assertOk()->json('data.widgets');

        $this->assertSame(0, $widgets['cases']['data']['total']);
        $this->assertSame([['name' => 'Paridhi Ojha', 'practice' => 'Paridhi Ojha', 'phone' => '+919700000002', 'email' => $advocate->email]], $widgets['advocate']['data']['items']);
    }

    public function test_client_dashboard_uses_linked_cases(): void
    {
        $this->travelTo(now('Asia/Kolkata')->setDate(2026, 12, 8)->setTime(10, 0));
        $user = $this->makeUser(PlatformRole::Client);
        $advocate = $this->practiceOwner(['name' => 'Asha Verma', 'phone' => '+919700000001']);
        $client = $this->linkedClient($advocate, $user);
        $this->caseOf($advocate, [$client], ['title' => 'Later', 'status' => 'active', 'next_hearing_date' => '2026-12-20']);
        $this->caseOf($advocate, [$client], ['title' => 'Sooner', 'status' => 'pending', 'next_hearing_date' => '2026-12-09']);
        $this->caseOf($advocate, [$client], ['title' => 'Past', 'status' => 'closed', 'next_hearing_date' => '2026-11-01']);

        $widgets = $this->withHeaders($this->bearer($user))->getJson('/api/v1/dashboard/client')->assertOk()->json('data.widgets');

        $this->assertTrue($widgets['cases']['data']['linked']);
        $this->assertSame(3, $widgets['cases']['data']['total']);
        $this->assertSame('Sooner', $widgets['next_hearing']['data']['case']['title']);
        $this->assertSame('2026-12-09', $widgets['next_hearing']['data']['case']['date']);
        $this->assertSame(['active' => 1, 'pending' => 1, 'closed' => 1], $widgets['case_status']['data']);
        $this->assertSame([['name' => 'Asha Verma', 'practice' => 'Asha Verma', 'phone' => '+919700000001', 'email' => $advocate->email]], $widgets['advocate']['data']['items']);
        $this->assertSame(['total' => 0, 'recent' => []], $widgets['documents']['data']);
    }
}
