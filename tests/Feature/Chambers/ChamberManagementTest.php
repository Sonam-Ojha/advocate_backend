<?php

namespace Tests\Feature\Chambers;

use App\Enums\MembershipRole;
use App\Enums\PlatformRole;
use App\Models\ChamberActivity;
use App\Models\ChamberStatistic;
use App\Models\Client;
use App\Models\LegalCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AuthTestHelpers;
use Tests\Support\ChamberTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 08: chambers, practice selection (X-Practice) and data isolation. */
class ChamberManagementTest extends TestCase
{
    use AuthTestHelpers, ChamberTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_an_advocate_creates_a_chamber_and_becomes_its_owner(): void
    {
        $advocate = $this->practiceOwner();

        $response = $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/chambers', [
            'name' => '  Rao & Associates Chambers ',
            'city' => 'Lucknow',
            'court' => 'Allahabad High Court, Lucknow Bench',
            'phone' => '+91 98765 43210',
        ])->assertCreated();

        $chamber = $response->json('data.chamber');
        $this->assertSame('Rao & Associates Chambers', $chamber['name']);
        $this->assertSame('owner', $chamber['role']);
        $this->assertSame('+919876543210', $chamber['phone']);
        $this->assertSame(['uuid' => $advocate->uuid, 'name' => $advocate->name], $chamber['owner']);
        $this->assertContains('members.manage', $chamber['permissions']);
        $this->assertSame(['members' => 1, 'pending_invitations' => 0], $chamber['counts']);
        $this->assertArrayNotHasKey('id', $chamber);

        $this->assertSame('chamber_created', ChamberActivity::query()->sole()->type->value);
        $this->assertSame(1, ChamberStatistic::query()->sole()->members);

        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/chambers', ['name' => 'X'])
            ->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->withHeaders($this->bearer($this->makeUser(PlatformRole::Client)))->postJson('/api/v1/chambers', ['name' => 'Client chamber'])
            ->assertForbidden();
    }

    public function test_only_members_see_a_chamber_and_only_managers_edit_it(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $junior = $this->joinChamber($chamber, MembershipRole::JuniorAdvocate);
        $stranger = $this->practiceOwner();

        $this->withHeaders($this->bearer($junior))->getJson("/api/v1/chambers/{$chamber->uuid}")
            ->assertOk()->assertJsonPath('data.chamber.role', 'junior_advocate')
            ->assertJsonPath('data.chamber.permissions', ['hearings.manage', 'documents.upload']);
        $this->withHeaders($this->bearer($stranger))->getJson("/api/v1/chambers/{$chamber->uuid}")->assertNotFound();
        // A stranger's own practice is not a chamber URL either.
        $this->withHeaders($this->bearer($owner))->getJson('/api/v1/chambers/'.$this->ownPractice($stranger)->uuid)->assertNotFound();

        $this->withHeaders($this->bearer($junior))->patchJson("/api/v1/chambers/{$chamber->uuid}", ['name' => 'Renamed'])
            ->assertForbidden()->assertJsonPath('code', 'permission_denied')->assertJsonPath('meta.permission', 'members.manage');
        $this->withHeaders($this->bearer($owner))->patchJson("/api/v1/chambers/{$chamber->uuid}", ['name' => 'Mehta & Rao Chambers', 'court' => ''])
            ->assertOk()->assertJsonPath('data.chamber.name', 'Mehta & Rao Chambers')->assertJsonPath('data.chamber.court', null);
        $this->assertSame(['name'], ChamberActivity::query()->where('type', 'chamber_updated')->sole()->properties['fields']);
    }

    public function test_practices_lists_the_independent_practice_first_and_the_header_selects_one(): void
    {
        $owner = $this->practiceOwner(['name' => 'Anil Mehta']);
        $chamber = $this->chamberOf($owner, 'Zenith Chambers');
        $member = $this->joinChamber($chamber, MembershipRole::Advocate);

        $items = $this->withHeaders($this->bearer($member))->getJson('/api/v1/practices')->assertOk()->json('data');
        $this->assertSame([$this->ownPractice($member)->uuid, $chamber->uuid], array_column($items['items'], 'uuid'));
        $this->assertSame($this->ownPractice($member)->uuid, $items['default']);
        $this->assertSame(['individual_practice', 'chamber'], array_column($items['items'], 'type'));
        $this->assertSame([true, false], array_column($items['items'], 'is_default'));
        $this->assertSame(['owner', 'advocate'], array_column($items['items'], 'role'));
        $this->assertSame(2, $items['items'][1]['members']);

        // The dashboard follows the header.
        $this->withHeaders($this->bearer($member))->getJson('/api/v1/dashboard/advocate')
            ->assertOk()->assertJsonPath('data.practice.type', 'individual_practice');
        $this->withHeaders($this->inPractice($member, $chamber))->getJson('/api/v1/dashboard/advocate')
            ->assertOk()->assertJsonPath('data.practice.uuid', $chamber->uuid)
            ->assertJsonPath('data.practice.role', 'advocate')
            ->assertJsonPath('data.widgets.chambers.data.memberships.0.uuid', $chamber->uuid);

        // Not a member (or an unknown uuid): refused, never silently another practice.
        $this->withHeaders($this->inPractice($member, $this->ownPractice($owner)))->getJson('/api/v1/cases')
            ->assertForbidden()->assertJsonPath('code', 'practice_unavailable');
    }

    public function test_independent_practice_and_chambers_are_strictly_isolated(): void
    {
        $owner = $this->practiceOwner();
        $chamberA = $this->chamberOf($owner, 'Chamber A');
        $otherOwner = $this->practiceOwner();
        $chamberB = $this->chamberOf($otherOwner, 'Chamber B');
        $advocate = $this->joinChamber($chamberA, MembershipRole::SeniorAdvocate);
        $this->joinChamber($chamberB, MembershipRole::SeniorAdvocate, $advocate);

        $own = $this->ownPractice($advocate);
        $ownCase = $this->caseOf($advocate, [], ['title' => 'Own practice matter']);
        $caseA = $this->chamberCase($chamberA, $owner, [], ['title' => 'Chamber A matter']);
        $caseB = $this->chamberCase($chamberB, $otherOwner, [], ['title' => 'Chamber B matter']);

        $titles = fn (array $headers) => collect($this->withHeaders($headers)->getJson('/api/v1/cases')->assertOk()->json('data.items'))->pluck('title')->all();
        $this->assertSame(['Own practice matter'], $titles($this->bearer($advocate)));
        $this->assertSame(['Own practice matter'], $titles($this->inPractice($advocate, $own)));
        $this->assertSame(['Chamber A matter'], $titles($this->inPractice($advocate, $chamberA)));
        $this->assertSame(['Chamber B matter'], $titles($this->inPractice($advocate, $chamberB)));

        // A record of another practice is 404 from the wrong practice, even for a member of both.
        $this->withHeaders($this->inPractice($advocate, $chamberA))->getJson("/api/v1/cases/{$caseB->uuid}")->assertNotFound();
        $this->withHeaders($this->inPractice($advocate, $chamberB))->getJson("/api/v1/cases/{$ownCase->uuid}")->assertNotFound();
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/cases/{$caseA->uuid}")->assertNotFound();

        // The chamber owner never sees the member's own practice.
        $this->withHeaders($this->inPractice($owner, $chamberA))->getJson("/api/v1/cases/{$ownCase->uuid}")->assertNotFound();

        // New records land in the selected practice.
        $client = $this->withHeaders($this->inPractice($advocate, $chamberA))->postJson('/api/v1/clients', [
            'type' => 'individual', 'name' => 'Sunita Verma', 'phone' => '+919811122233', 'preferred_locale' => 'hi',
        ])->assertCreated()->json('data.client.uuid');
        $this->assertSame($chamberA->id, Client::query()->where('uuid', $client)->value('organization_id'));
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/clients/{$client}")->assertNotFound();
        $this->assertSame(1, LegalCase::query()->where('organization_id', $own->id)->count());
    }

    public function test_statistics_command_rebuilds_every_chamber(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $this->joinChamber($chamber, MembershipRole::JuniorAdvocate);
        $this->joinChamber($chamber, MembershipRole::SeniorAdvocate);
        $this->chamberCase($chamber, $owner, [], ['status' => 'active']);
        ChamberStatistic::query()->delete();

        $this->artisan('legalworkspace:refresh-chamber-statistics')->assertSuccessful();

        $row = ChamberStatistic::query()->sole();
        $this->assertSame([3, 1, 1, 1], [$row->members, $row->senior_advocates, $row->junior_advocates, $row->cases]);
        $this->assertSame($chamber->id, $row->organization_id);
        $this->assertArrayNotHasKey('organization_id', $row->toArray());
    }
}
