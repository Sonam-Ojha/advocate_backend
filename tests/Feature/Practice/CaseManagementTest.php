<?php

namespace Tests\Feature\Practice;

use App\Enums\MembershipRole;
use App\Enums\PlatformRole;
use App\Models\AdvocateStatistic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

class CaseManagementTest extends TestCase
{
    use AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    private function payload(array $clientUuids, array $overrides = []): array
    {
        return [
            'title' => 'Sharma v. State of Uttar Pradesh',
            'case_number' => 'Crl.A. 123/2024',
            'cnr_number' => 'upal01-001234-2024',
            'filing_year' => 2024,
            'category' => 'criminal',
            'case_type' => 'Criminal Appeal',
            'court_name' => 'High Court of Judicature at Allahabad',
            'court_location' => 'Lucknow Bench',
            'judge_name' => 'Hon. Justice A. Kumar',
            'petitioner' => 'Rakesh Sharma',
            'respondent' => 'State of Uttar Pradesh',
            'opposing_advocate' => 'Additional Government Advocate',
            'client_side' => 'petitioner',
            'status' => 'active',
            'priority' => 'high',
            'filed_on' => '2024-03-14',
            'next_hearing_date' => '2026-12-15',
            'description' => 'Appeal against conviction.',
            'client_ids' => $clientUuids,
            'acts' => [
                ['act' => 'Bharatiya Nyaya Sanhita, 2023', 'sections' => '318, 316(2)'],
                ['act' => 'Bharatiya Nagarik Suraksha Sanhita, 2023', 'sections' => '415'],
            ],
            ...$overrides,
        ];
    }

    public function test_case_endpoints_require_an_advocate(): void
    {
        $this->getJson('/api/v1/cases')->assertUnauthorized();
        $this->withHeaders($this->bearer($this->makeUser(PlatformRole::Client)))->getJson('/api/v1/cases')->assertForbidden();
    }

    public function test_advocate_creates_a_case_with_several_clients_and_acts(): void
    {
        $advocate = $this->practiceOwner();
        $a = $this->clientOf($advocate, ['name' => 'Rakesh Sharma']);
        $b = $this->clientOf($advocate, ['name' => 'Meena Sharma']);

        $response = $this->withHeaders($this->bearer($advocate))
            ->postJson('/api/v1/cases', $this->payload([$a->uuid, $b->uuid]))
            ->assertCreated();

        $response
            ->assertJsonPath('data.case.cnr_number', 'UPAL010012342024')
            ->assertJsonPath('data.case.category', 'criminal')
            ->assertJsonPath('data.case.status', 'active')
            ->assertJsonPath('data.case.priority', 'high')
            ->assertJsonPath('data.case.client_side', 'petitioner')
            ->assertJsonPath('data.case.next_hearing_date', '2026-12-15')
            ->assertJsonPath('data.case.filed_on', '2024-03-14')
            ->assertJsonPath('data.case.acts.0', ['act' => 'Bharatiya Nyaya Sanhita, 2023', 'sections' => '318, 316(2)'])
            ->assertJsonPath('data.case.acts.1.sections', '415')
            ->assertJsonPath('data.case.advocate.name', $advocate->name)
            // "case created" + "hearing scheduled" (the next hearing date becomes a hearing, Phase 07).
            ->assertJsonPath('data.counts.timeline', 2)
            ->assertJsonPath('data.counts.hearings', 1);
        $this->assertEqualsCanonicalizing(['Rakesh Sharma', 'Meena Sharma'], collect($response->json('data.case.clients'))->pluck('name')->all());

        // The same client can be on several cases.
        $this->withHeaders($this->bearer($advocate))
            ->postJson('/api/v1/cases', $this->payload([$a->uuid], ['cnr_number' => null, 'title' => 'Second matter']))
            ->assertCreated();
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/clients/{$a->uuid}")->assertJsonCount(2, 'data.cases');

        $stats = AdvocateStatistic::where('advocate_id', $advocate->id)->first();
        $this->assertSame([2, 2], [$stats->cases_total, $stats->cases_active]);
    }

    public function test_case_validation(): void
    {
        $advocate = $this->practiceOwner();
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson('/api/v1/cases', [
            'title' => 'X', 'cnr_number' => 'ABC123', 'category' => 'space', 'status' => 'lost', 'priority' => 'meh',
            'filed_on' => now()->addDay()->toDateString(), 'next_hearing_date' => '15/12/2026', 'client_ids' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'title', 'cnr_number', 'category', 'status', 'priority', 'filed_on', 'next_hearing_date', 'client_ids',
        ]);
    }

    public function test_cnr_is_unique_within_a_practice_only(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate);
        $headers = $this->bearer($advocate);
        $this->withHeaders($headers)->postJson('/api/v1/cases', $this->payload([$client->uuid]))->assertCreated();

        $this->withHeaders($headers)->postJson('/api/v1/cases', $this->payload([$client->uuid]))
            ->assertUnprocessable()->assertJsonValidationErrors(['cnr_number']);

        $other = $this->practiceOwner();
        $otherClient = $this->clientOf($other);
        $this->withHeaders($this->bearer($other))->postJson('/api/v1/cases', $this->payload([$otherClient->uuid]))->assertCreated();
    }

    public function test_clients_must_belong_to_the_practice_and_not_be_archived(): void
    {
        $advocate = $this->practiceOwner();
        $archived = $this->clientOf($advocate);
        $archived->forceFill(['archived_at' => now()])->save();
        $foreign = $this->clientOf($this->practiceOwner());

        $this->withHeaders($this->bearer($advocate))
            ->postJson('/api/v1/cases', $this->payload([$archived->uuid, $foreign->uuid], ['cnr_number' => null]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['client_ids.0', 'client_ids.1']);
    }

    public function test_updating_a_case_records_the_timeline(): void
    {
        $advocate = $this->practiceOwner();
        $a = $this->clientOf($advocate, ['name' => 'First client']);
        $b = $this->clientOf($advocate, ['name' => 'Second client']);
        $headers = $this->bearer($advocate);
        $uuid = $this->withHeaders($headers)->postJson('/api/v1/cases', $this->payload([$a->uuid]))->json('data.case.uuid');

        $this->withHeaders($headers)->patchJson("/api/v1/cases/{$uuid}", [
            'status' => 'pending',
            'next_hearing_date' => '2027-01-05',
            'judge_name' => 'Hon. Justice B. Singh',
            'client_ids' => [$b->uuid],
            'acts' => [['act' => 'Indian Contract Act, 1872', 'sections' => '73']],
        ])->assertOk()
            ->assertJsonPath('data.case.status', 'pending')
            ->assertJsonPath('data.case.judge_name', 'Hon. Justice B. Singh')
            ->assertJsonPath('data.case.clients.0.name', 'Second client')
            ->assertJsonPath('data.case.acts', [['act' => 'Indian Contract Act, 1872', 'sections' => '73']]);

        $timeline = collect($this->withHeaders($headers)->getJson("/api/v1/cases/{$uuid}/timeline?per_page=50")->assertOk()->json('data.items'));
        $byType = $timeline->keyBy('type');

        $this->assertSame(['from' => 'active', 'to' => 'pending'], $byType['status_changed']['properties']);
        $this->assertTrue($byType['status_changed']['client_visible']);
        $this->assertSame(['from' => '2026-12-15', 'to' => '2027-01-05'], $byType['hearing_date_changed']['properties']);
        $this->assertSame(['client' => 'Second client'], $byType['client_linked']['properties']);
        $this->assertSame(['client' => 'First client'], $byType['client_unlinked']['properties']);
        $this->assertFalse($byType['client_linked']['client_visible']);
        $updated = $timeline->where('type', 'case_updated')->pluck('properties.fields')->flatten()->all();
        $this->assertContains('judge_name', $updated);
        $this->assertContains('acts', $updated);
        $this->assertSame($advocate->name, $byType['case_created']['actor']['name']);

        // An update that changes nothing adds nothing.
        $count = $timeline->count();
        $this->withHeaders($headers)->patchJson("/api/v1/cases/{$uuid}", ['status' => 'pending', 'next_hearing_date' => '2027-01-05'])->assertOk();
        $this->withHeaders($headers)->getJson("/api/v1/cases/{$uuid}/timeline?per_page=50")->assertJsonPath('data.pagination.total', $count);
    }

    public function test_archive_blocks_changes_until_restored(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)]);
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson("/api/v1/cases/{$case->uuid}/archive")->assertOk()->assertJsonPath('data.case.archived', true);
        $this->withHeaders($headers)->patchJson("/api/v1/cases/{$case->uuid}", ['title' => 'New title'])->assertStatus(409)->assertJsonPath('code', 'case_archived');
        $this->withHeaders($headers)->postJson("/api/v1/cases/{$case->uuid}/notes", ['body' => 'x', 'visibility' => 'private'])->assertStatus(409);
        $this->withHeaders($headers)->getJson('/api/v1/cases')->assertJsonPath('data.pagination.total', 0);
        $this->withHeaders($headers)->getJson('/api/v1/cases?state=archived')->assertJsonPath('data.pagination.total', 1);
        $this->assertSame(1, AdvocateStatistic::where('advocate_id', $advocate->id)->value('cases_archived'));

        $this->withHeaders($headers)->postJson("/api/v1/cases/{$case->uuid}/restore")->assertOk()->assertJsonPath('data.case.archived', false);
        $this->withHeaders($headers)->patchJson("/api/v1/cases/{$case->uuid}", ['title' => 'New title'])->assertOk();
        $types = collect($this->withHeaders($headers)->getJson("/api/v1/cases/{$case->uuid}/timeline")->json('data.items'))->pluck('type')->all();
        $this->assertContains('case_archived', $types);
        $this->assertContains('case_restored', $types);
    }

    public function test_search_filters_sorting_and_pagination(): void
    {
        $this->travelTo(now()->setTimezone('Asia/Kolkata')->setTime(10, 0));
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate);
        $other = $this->clientOf($advocate);
        $today = now('Asia/Kolkata')->toDateString();
        $this->caseOf($advocate, [$client], ['title' => 'Alpha land dispute', 'category' => 'civil', 'status' => 'active', 'priority' => 'urgent', 'next_hearing_date' => $today, 'cnr_number' => 'DLHC010000012024']);
        $this->caseOf($advocate, [$client], ['title' => 'Beta bail', 'category' => 'criminal', 'status' => 'pending', 'next_hearing_date' => now('Asia/Kolkata')->addDays(3)->toDateString(), 'petitioner' => 'Gupta']);
        $this->caseOf($advocate, [$other], ['title' => 'Gamma divorce', 'category' => 'family', 'status' => 'closed', 'next_hearing_date' => null]);
        $this->caseOf($advocate, [$other], ['title' => 'Delta recovery', 'category' => 'civil', 'status' => 'active', 'next_hearing_date' => now('Asia/Kolkata')->subDays(2)->toDateString()]);
        $headers = $this->bearer($advocate);

        $titles = fn (string $query) => collect($this->withHeaders($headers)->getJson('/api/v1/cases'.$query)->assertOk()->json('data.items'))->pluck('title')->all();

        // Default sort: soonest hearing first, cases without a date last.
        $this->assertSame(['Delta recovery', 'Alpha land dispute', 'Beta bail', 'Gamma divorce'], $titles(''));
        $this->assertSame(['Alpha land dispute'], $titles('?q=dlhc01'));
        $this->assertSame(['Beta bail'], $titles('?q=gupta'));
        $this->assertSame(['Delta recovery', 'Alpha land dispute'], $titles('?category=civil'));
        $this->assertSame(['Beta bail'], $titles('?status=pending'));
        $this->assertSame(['Alpha land dispute'], $titles('?priority=urgent'));
        $this->assertSame(['Alpha land dispute'], $titles('?hearing=today'));
        $this->assertSame(['Alpha land dispute', 'Beta bail'], $titles('?hearing=week'));
        $this->assertSame(['Delta recovery'], $titles('?hearing=overdue'));
        $this->assertSame(['Gamma divorce'], $titles('?hearing=none'));
        $this->assertSame(['Delta recovery', 'Gamma divorce'], $titles('?client='.$other->uuid));
        $this->assertSame(['Alpha land dispute', 'Beta bail', 'Delta recovery', 'Gamma divorce'], $titles('?sort=title'));

        $this->withHeaders($headers)->getJson('/api/v1/cases?per_page=3&page=2')
            ->assertJsonPath('data.pagination', ['page' => 2, 'per_page' => 3, 'total' => 4, 'last_page' => 2])
            ->assertJsonCount(1, 'data.items');
    }

    public function test_case_isolation_between_practices_and_members(): void
    {
        $owner = $this->practiceOwner();
        $member = $this->practiceMember($owner);
        $outsider = $this->practiceOwner();
        $ownersCase = $this->caseOf($owner, [$this->clientOf($owner)], ['title' => 'Owner case']);
        $membersCase = $this->caseOf($member, [$this->clientOf($member)], ['title' => 'Member case']);

        $titles = fn ($user) => collect($this->withHeaders($this->bearer($user))->getJson('/api/v1/cases')->json('data.items'))->pluck('title')->sort()->values()->all();
        $this->assertSame(['Member case', 'Owner case'], $titles($owner));
        $this->assertSame(['Member case'], $titles($member));
        $this->assertSame([], $titles($outsider));

        $outsiderHeaders = $this->bearer($outsider);
        foreach ([
            ['getJson', "/api/v1/cases/{$ownersCase->uuid}"],
            ['patchJson', "/api/v1/cases/{$ownersCase->uuid}"],
            ['postJson', "/api/v1/cases/{$ownersCase->uuid}/archive"],
            ['getJson', "/api/v1/cases/{$ownersCase->uuid}/notes"],
            ['postJson', "/api/v1/cases/{$ownersCase->uuid}/notes"],
            ['getJson', "/api/v1/cases/{$ownersCase->uuid}/timeline"],
            ['postJson', "/api/v1/cases/{$ownersCase->uuid}/timeline"],
        ] as [$method, $url]) {
            $this->withHeaders($outsiderHeaders)->{$method}($url, ['title' => 'Hijack', 'body' => 'x', 'visibility' => 'private', 'occurred_on' => '2026-12-01', 'client_visible' => false])
                ->assertNotFound();
        }
        $this->withHeaders($this->bearer($member))->getJson("/api/v1/cases/{$ownersCase->uuid}")->assertNotFound();
        $this->withHeaders($this->bearer($owner))->getJson("/api/v1/cases/{$membersCase->uuid}")->assertOk();
        $this->assertSame('Owner case', $ownersCase->fresh()->title);
        $this->assertNull($ownersCase->fresh()->archived_at);

        // A member cannot attach a client they are not responsible for.
        $ownersClient = $this->clientOf($owner);
        $this->withHeaders($this->bearer($member))->patchJson("/api/v1/cases/{$membersCase->uuid}", ['client_ids' => [$ownersClient->uuid]])
            ->assertUnprocessable()->assertJsonValidationErrors(['client_ids.0']);
        $this->assertSame(MembershipRole::Advocate->value, $member->organizations()->first()->pivot->role);
    }
}
