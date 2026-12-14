<?php

namespace Tests\Feature\Chambers;

use App\Enums\MembershipRole;
use App\Enums\PlatformRole;
use App\Models\ChamberActivity;
use App\Models\ChamberInvitation;
use App\Models\ChamberStatistic;
use App\Models\NotificationDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Support\AuthTestHelpers;
use Tests\Support\ChamberTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 08: inviting advocates to a chamber — accept, reject, cancel, expire. */
class ChamberInvitationTest extends TestCase
{
    use AuthTestHelpers, ChamberTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function invite(array $headers, string $chamber, array $data): TestResponse
    {
        return $this->withHeaders($headers)->postJson("/api/v1/chambers/{$chamber}/invitations", $data);
    }

    public function test_owner_invites_an_existing_advocate_who_accepts_and_joins(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $junior = $this->practiceOwner(['phone' => '+919812345678', 'name' => 'Kavya Joshi']);

        $invitation = $this->invite($this->bearer($owner), $chamber->uuid, [
            'contact' => '+91 98123-45678', 'role' => 'junior_advocate', 'message' => 'Welcome aboard',
        ])->assertCreated()->json('data.invitation');
        $this->assertSame('+919812345678', $invitation['contact']);
        $this->assertSame('pending', $invitation['status']);
        $this->assertSame('junior_advocate', $invitation['role']);
        $this->assertSame(now()->addDays(7)->toDateString(), Carbon::parse($invitation['expires_at'])->toDateString());

        // The invitee was told in-app; the delivery row holds no contact or text.
        $deliveries = NotificationDelivery::query()->where('user_id', $junior->id)->get();
        $this->assertContains('in_app', $deliveries->pluck('channel')->map(fn ($c) => $c->value ?? $c)->all());
        $this->assertSame(['chambers.invitation'], $deliveries->pluck('kind')->unique()->values()->all());
        $this->assertStringNotContainsString('98123', json_encode($deliveries->toArray()));

        $mine = $this->withHeaders($this->bearer($junior))->getJson('/api/v1/chamber-invitations')->assertOk()->json('data.items');
        $this->assertCount(1, $mine);
        $this->assertSame('+91•••••45678', $mine[0]['contact']);
        $this->assertSame(['uuid' => $chamber->uuid, 'name' => 'Mehta Chambers'], $mine[0]['chamber']);

        $practice = $this->withHeaders($this->bearer($junior))->postJson("/api/v1/chamber-invitations/{$invitation['uuid']}/accept")
            ->assertOk()->json('data.practice');
        $this->assertSame($chamber->uuid, $practice['uuid']);
        $this->assertSame('junior_advocate', $practice['role']);
        $this->assertFalse($practice['is_default']);

        $this->withHeaders($this->bearer($owner))->getJson("/api/v1/chambers/{$chamber->uuid}/members")
            ->assertOk()->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.is_owner', true)
            ->assertJsonPath('data.items.1.name', 'Kavya Joshi')
            ->assertJsonPath('data.items.1.phone', '+919812345678');
        // Members without members.manage / members.invite do not get contact details.
        $this->assertArrayNotHasKey('phone', $this->withHeaders($this->bearer($junior))->getJson("/api/v1/chambers/{$chamber->uuid}/members")->json('data.items.0'));

        $this->assertSame(['member_invited', 'invitation_accepted'], ChamberActivity::query()->where('type', '!=', 'chamber_created')->orderBy('id')->pluck('type')->map->value->all());
        $this->assertSame('chambers.invitation_accepted', NotificationDelivery::query()->where('user_id', $owner->id)->value('kind'));
        $stats = ChamberStatistic::query()->sole();
        $this->assertSame([2, 1, 1, 1], [$stats->members, $stats->junior_advocates, $stats->invitations_sent, $stats->invitations_accepted]);

        // Answered: not pending any more.
        $this->withHeaders($this->bearer($junior))->postJson("/api/v1/chamber-invitations/{$invitation['uuid']}/reject")
            ->assertStatus(409)->assertJsonPath('code', 'invitation_not_pending');
    }

    public function test_invitation_rules_duplicates_and_permissions(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $member = $this->joinChamber($chamber, MembershipRole::Advocate);
        $junior = $this->joinChamber($chamber, MembershipRole::JuniorAdvocate);
        $senior = $this->joinChamber($chamber, MembershipRole::SeniorAdvocate);

        $this->invite($this->bearer($owner), $chamber->uuid, ['contact' => 'not a contact', 'role' => 'advocate'])
            ->assertUnprocessable()->assertJsonValidationErrors(['contact']);
        $this->invite($this->bearer($owner), $chamber->uuid, ['contact' => '+919800000001', 'role' => 'owner'])
            ->assertUnprocessable()->assertJsonValidationErrors(['role']);
        $this->invite($this->bearer($owner), $chamber->uuid, ['contact' => $member->phone, 'role' => 'advocate'])
            ->assertUnprocessable()->assertJsonPath('errors.contact.0', __('chambers.validation.already_member'));

        // Same answer whether or not an account exists; a second pending invitation is refused.
        $this->invite($this->bearer($owner), $chamber->uuid, ['contact' => 'New.Junior@Example.com', 'role' => 'junior_advocate'])
            ->assertCreated()->assertJsonPath('data.invitation.contact', 'new.junior@example.com');
        $this->invite($this->bearer($owner), $chamber->uuid, ['contact' => 'new.junior@example.com', 'role' => 'advocate'])
            ->assertUnprocessable()->assertJsonPath('errors.contact.0', __('chambers.validation.already_invited'));

        // Juniors cannot invite; seniors invite (members.invite) but not seniors (needs members.manage).
        $this->invite($this->bearer($junior), $chamber->uuid, ['contact' => '+919800000002', 'role' => 'staff'])
            ->assertForbidden()->assertJsonPath('meta.permission', 'members.invite');
        $this->invite($this->bearer($senior), $chamber->uuid, ['contact' => '+919800000003', 'role' => 'senior_advocate'])
            ->assertUnprocessable()->assertJsonValidationErrors(['role']);
        $this->invite($this->bearer($senior), $chamber->uuid, ['contact' => '+919800000003', 'role' => 'advocate'])->assertCreated();

        $this->withHeaders($this->bearer($senior))->getJson("/api/v1/chambers/{$chamber->uuid}/invitations")->assertOk()->assertJsonCount(2, 'data.items');
        $this->withHeaders($this->bearer($member))->getJson("/api/v1/chambers/{$chamber->uuid}/invitations")->assertForbidden();
        $this->invite($this->bearer($this->practiceOwner()), $chamber->uuid, ['contact' => '+919800000004', 'role' => 'advocate'])->assertNotFound();
    }

    public function test_reject_cancel_and_addressing(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $invitee = $this->practiceOwner(['email' => 'priya@example.com']);
        $other = $this->practiceOwner();

        $uuid = $this->invite($this->bearer($owner), $chamber->uuid, ['contact' => 'priya@example.com', 'role' => 'advocate'])->json('data.invitation.uuid');
        // Someone else cannot see or answer it.
        $this->withHeaders($this->bearer($other))->getJson('/api/v1/chamber-invitations')->assertOk()->assertJsonCount(0, 'data.items');
        $this->withHeaders($this->bearer($other))->postJson("/api/v1/chamber-invitations/{$uuid}/accept")->assertNotFound();

        $this->withHeaders($this->bearer($invitee))->postJson("/api/v1/chamber-invitations/{$uuid}/reject")
            ->assertOk()->assertJsonPath('data.invitation.status', 'rejected');
        $this->assertSame('chambers.invitation_rejected', NotificationDelivery::query()->where('user_id', $owner->id)->value('kind'));
        $this->withHeaders($this->bearer($owner))->getJson("/api/v1/chambers/{$chamber->uuid}")->assertJsonPath('data.chamber.counts.members', 1);

        // Re-invite, then cancel: the invitee can no longer accept.
        $second = $this->invite($this->bearer($owner), $chamber->uuid, ['contact' => 'priya@example.com', 'role' => 'advocate'])->json('data.invitation.uuid');
        $this->withHeaders($this->bearer($owner))->deleteJson("/api/v1/chambers/{$chamber->uuid}/invitations/{$second}")
            ->assertOk()->assertJsonPath('data.invitation.status', 'cancelled');
        $this->withHeaders($this->bearer($owner))->deleteJson("/api/v1/chambers/{$chamber->uuid}/invitations/{$second}")->assertStatus(409);
        $this->withHeaders($this->bearer($invitee))->postJson("/api/v1/chamber-invitations/{$second}/accept")
            ->assertStatus(409)->assertJsonPath('code', 'invitation_not_pending');

        // Clients cannot use chamber invitations.
        $client = $this->makeUser(PlatformRole::Client, ['email' => 'client@example.com']);
        $third = $this->invite($this->bearer($owner), $chamber->uuid, ['contact' => 'client@example.com', 'role' => 'staff'])->json('data.invitation.uuid');
        $this->withHeaders($this->bearer($client))->postJson("/api/v1/chamber-invitations/{$third}/accept")->assertForbidden();
        $this->assertSame(0, NotificationDelivery::query()->where('user_id', $client->id)->count());
    }

    public function test_invitations_expire_and_cannot_be_accepted_late(): void
    {
        Carbon::setTestNow('2026-12-08 10:00:00');
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $late = $this->practiceOwner(['phone' => '+919822222222']);
        $later = $this->practiceOwner(['phone' => '+919833333333']);
        $first = $this->invite($this->bearer($owner), $chamber->uuid, ['contact' => '+919822222222', 'role' => 'advocate'])->json('data.invitation.uuid');
        $this->invite($this->bearer($owner), $chamber->uuid, ['contact' => '+919833333333', 'role' => 'advocate'])->assertCreated();

        Carbon::setTestNow('2026-12-15 10:00:01');
        $this->withHeaders($this->bearer($late))->getJson('/api/v1/chamber-invitations')->assertJsonCount(0, 'data.items');
        $this->withHeaders($this->bearer($late))->postJson("/api/v1/chamber-invitations/{$first}/accept")
            ->assertStatus(410)->assertJsonPath('code', 'invitation_expired');
        $this->assertSame('expired', ChamberInvitation::query()->where('uuid', $first)->sole()->status->value);

        $this->artisan('legalworkspace:expire-chamber-invitations')->expectsOutputToContain('Expired 1')->assertSuccessful();
        $this->assertSame(2, ChamberInvitation::query()->where('status', 'expired')->count());
        $this->assertSame(2, ChamberActivity::query()->where('type', 'invitation_expired')->count());
        $this->assertSame(2, ChamberStatistic::query()->sole()->invitations_expired);
        $this->assertSame(1, $this->ownPractice($later)->activeMembers()->count());

        // An expired contact can be invited again.
        $this->invite($this->bearer($owner), $chamber->uuid, ['contact' => '+919822222222', 'role' => 'advocate'])->assertCreated();
    }

    public function test_a_removed_member_invited_again_becomes_active_with_the_new_role(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $member = $this->joinChamber($chamber, MembershipRole::Advocate);
        $this->withHeaders($this->bearer($owner))->deleteJson("/api/v1/chambers/{$chamber->uuid}/members/{$member->uuid}")->assertOk();

        $uuid = $this->invite($this->bearer($owner), $chamber->uuid, ['contact' => $member->phone, 'role' => 'senior_advocate'])->json('data.invitation.uuid');
        $this->withHeaders($this->bearer($member))->postJson("/api/v1/chamber-invitations/{$uuid}/accept")
            ->assertOk()->assertJsonPath('data.practice.role', 'senior_advocate');
        $this->withHeaders($this->inPractice($member, $chamber))->getJson('/api/v1/cases')->assertOk();
    }
}
