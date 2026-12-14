<?php

namespace Tests\Feature\Messaging;

use App\Enums\MembershipRole;
use App\Models\ConversationMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AuthTestHelpers;
use Tests\Support\ChamberTestHelpers;
use Tests\Support\DocumentTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\MessagingTestHelpers;
use Tests\Support\NetworkFinanceTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 14 groups: public / private, join requests, invitations, roles, removal, leaving,
 * ownership transfer, admins-only posting and chamber groups.
 */
class GroupTest extends TestCase
{
    use AuthTestHelpers, ChamberTestHelpers, DocumentTestHelpers, HearingTestHelpers, MessagingTestHelpers, NetworkFinanceTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->setUpDocuments();
        $this->freezeNow('2026-12-15 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function membership(string $group, User $user): ?ConversationMember
    {
        return ConversationMember::query()->whereHas('conversation', fn ($q) => $q->where('uuid', $group))
            ->where('user_id', $user->id)->whereNull('left_at')->first();
    }

    public function test_public_group_with_approval_and_private_group_hidden(): void
    {
        $owner = $this->practiceOwner();
        $asker = $this->practiceOwner();
        $public = $this->group($owner, ['name' => 'Criminal law updates', 'join_approval' => true]);
        $private = $this->group($owner, ['name' => 'Private circle', 'visibility' => 'private']);

        $found = $this->withHeaders($this->bearer($asker))->getJson('/api/v1/chat/groups/discover')->assertOk()->json('data.items');
        $this->assertSame([$public], collect($found)->pluck('uuid')->all());
        $this->withHeaders($this->bearer($asker))->getJson("/api/v1/chat/groups/{$private}")->assertNotFound();
        $this->withHeaders($this->bearer($asker))->getJson("/api/v1/chat/conversations/{$public}/messages")->assertNotFound();

        $this->withHeaders($this->bearer($asker))->postJson("/api/v1/chat/groups/{$public}/join", ['message' => 'I practise at the sessions court'])
            ->assertOk()->assertJsonPath('data.status', 'requested');
        $request = $this->withHeaders($this->bearer($owner))->getJson("/api/v1/chat/groups/{$public}/requests")->assertOk()->json('data.items.0.uuid');
        $this->withHeaders($this->bearer($owner))->postJson("/api/v1/chat/groups/{$public}/requests/{$request}", ['approve' => true])->assertOk();
        $this->assertNotNull($this->membership($public, $asker));
        $this->say($asker, $public, 'Thank you for adding me')->assertCreated();
    }

    public function test_open_public_group_joins_at_once_and_clients_cannot_use_groups(): void
    {
        $owner = $this->practiceOwner();
        $group = $this->group($owner, ['join_approval' => false]);
        $this->withHeaders($this->bearer($this->practiceOwner()))->postJson("/api/v1/chat/groups/{$group}/join")->assertOk()->assertJsonPath('data.status', 'joined');

        $clientUser = $this->portalUser($this->clientOf($owner));
        $this->withHeaders($this->bearer($clientUser))->postJson('/api/v1/chat/groups', ['name' => 'Clients', 'visibility' => 'public'])->assertForbidden();
        $this->withHeaders($this->bearer($clientUser))->postJson("/api/v1/chat/groups/{$group}/join")->assertForbidden();
    }

    public function test_invitations_need_a_relationship_and_can_be_declined(): void
    {
        $owner = $this->practiceOwner();
        $friend = $this->practiceOwner();
        $unknown = $this->practiceOwner();
        $this->listProfile($friend);
        $this->connect($owner, $friend);
        $group = $this->group($owner, ['visibility' => 'private']);

        $this->withHeaders($this->bearer($owner))->postJson("/api/v1/chat/groups/{$group}/members", ['users' => [$unknown->uuid]])
            ->assertUnprocessable()->assertJsonPath('code', 'invite_not_allowed');
        $this->withHeaders($this->bearer($owner))->postJson("/api/v1/chat/groups/{$group}/members", ['users' => [$friend->uuid]])->assertOk()
            ->assertJsonPath('data.count', 1);

        $invitation = $this->withHeaders($this->bearer($friend))->getJson('/api/v1/chat/group-invitations')->assertOk()->json('data.items.0.uuid');
        // An invited person can see the group (not its messages) before answering.
        $this->withHeaders($this->bearer($friend))->getJson("/api/v1/chat/groups/{$group}")->assertOk()->assertJsonPath('data.my_status', 'invited');
        $this->withHeaders($this->bearer($friend))->postJson("/api/v1/chat/group-invitations/{$invitation}", ['accept' => false])->assertOk();
        $this->assertNull($this->membership($group, $friend));
        $this->withHeaders($this->bearer($friend))->getJson("/api/v1/chat/groups/{$group}")->assertNotFound();
    }

    public function test_roles_removal_leaving_and_ownership_transfer(): void
    {
        $owner = $this->practiceOwner();
        $group = $this->group($owner, ['join_approval' => false]);
        [$admin, $member] = [$this->practiceOwner(), $this->practiceOwner()];
        foreach ([$admin, $member] as $user) {
            $this->withHeaders($this->bearer($user))->postJson("/api/v1/chat/groups/{$group}/join")->assertOk();
        }

        $this->withHeaders($this->bearer($admin))->patchJson("/api/v1/chat/groups/{$group}/members/{$member->uuid}", ['role' => 'admin'])->assertForbidden();
        $this->withHeaders($this->bearer($owner))->patchJson("/api/v1/chat/groups/{$group}/members/{$admin->uuid}", ['role' => 'admin'])->assertOk();
        $this->withHeaders($this->bearer($member))->patchJson("/api/v1/chat/groups/{$group}", ['name' => 'Renamed'])->assertForbidden();
        $this->withHeaders($this->bearer($admin))->patchJson("/api/v1/chat/groups/{$group}", ['name' => 'Renamed group'])->assertOk();
        $this->withHeaders($this->bearer($admin))->deleteJson("/api/v1/chat/groups/{$group}/members/{$owner->uuid}")->assertForbidden();
        $this->withHeaders($this->bearer($admin))->deleteJson("/api/v1/chat/groups/{$group}/members/{$member->uuid}")->assertOk();
        $this->withHeaders($this->bearer($member))->getJson("/api/v1/chat/conversations/{$group}/messages")->assertNotFound();

        $this->withHeaders($this->bearer($owner))->postJson("/api/v1/chat/groups/{$group}/leave")->assertStatus(409)->assertJsonPath('code', 'owner_must_transfer');
        $this->withHeaders($this->bearer($owner))->postJson("/api/v1/chat/groups/{$group}/transfer", ['user' => $admin->uuid])->assertOk();
        $this->assertSame('owner', $this->membership($group, $admin)->role->value);
        $this->withHeaders($this->bearer($owner))->postJson("/api/v1/chat/groups/{$group}/leave")->assertOk();
        $this->assertNull($this->membership($group, $owner));
    }

    public function test_admins_only_posting_and_announcements(): void
    {
        $owner = $this->practiceOwner();
        $group = $this->group($owner, ['join_approval' => false, 'posting' => 'admins']);
        $member = $this->practiceOwner();
        $this->withHeaders($this->bearer($member))->postJson("/api/v1/chat/groups/{$group}/join")->assertOk();

        $this->say($member, $group, 'Can I post?')->assertForbidden();
        $this->say($owner, $group, 'Court closed on Friday', ['announcement' => true])->assertCreated()->assertJsonPath('data.announcement', true);
        $message = $this->say($owner, $group, 'Pinned rules')->json('data.uuid');
        $this->withHeaders($this->bearer($member))->postJson("/api/v1/chat/messages/{$message}/pin")->assertForbidden();
        $this->withHeaders($this->bearer($owner))->postJson("/api/v1/chat/messages/{$message}/pin")->assertOk();
        $this->withHeaders($this->bearer($member))->getJson("/api/v1/chat/conversations/{$group}")->assertOk()
            ->assertJsonPath('data.pinned_messages.0.uuid', $message)->assertJsonPath('data.can.send', false);
    }

    public function test_chamber_groups_are_private_and_follow_chamber_membership(): void
    {
        $head = $this->practiceOwner();
        $chamber = $this->chamberOf($head);
        $junior = $this->joinChamber($chamber, MembershipRole::Advocate);
        $outsider = $this->practiceOwner();

        $this->withHeaders($this->bearer($junior))->postJson('/api/v1/chat/groups', ['name' => 'Juniors', 'visibility' => 'public', 'chamber' => $chamber->uuid])
            ->assertForbidden();
        $group = $this->group($head, ['name' => 'Chamber notices', 'visibility' => 'public', 'chamber' => $chamber->uuid, 'members' => [$junior->uuid]]);
        $this->withHeaders($this->bearer($head))->getJson("/api/v1/chat/groups/{$group}")->assertOk()->assertJsonPath('data.visibility', 'private');
        $this->assertNotNull($this->membership($group, $junior), 'chamber colleagues are added directly');
        $this->withHeaders($this->bearer($head))->postJson("/api/v1/chat/groups/{$group}/members", ['users' => [$outsider->uuid]])
            ->assertUnprocessable()->assertJsonPath('code', 'chamber_members_only');

        // Leaving the chamber removes the junior from its groups.
        $this->withHeaders($this->bearer($junior))->postJson("/api/v1/chambers/{$chamber->uuid}/leave")->assertOk();
        $this->assertNull($this->membership($group, $junior));
        $this->withHeaders($this->bearer($junior))->getJson("/api/v1/chat/conversations/{$group}/messages")->assertNotFound();
    }

    public function test_group_photo_is_validated_and_streamed_to_people_who_can_see_the_group(): void
    {
        $owner = $this->practiceOwner();
        $group = $this->group($owner, ['visibility' => 'private']);
        $this->withHeaders($this->bearer($owner))->post("/api/v1/chat/groups/{$group}/photo", ['photo' => $this->pdfFile()], ['Accept' => 'application/json'])
            ->assertUnprocessable();
        $this->withHeaders($this->bearer($owner))->post("/api/v1/chat/groups/{$group}/photo", ['photo' => $this->pngFile()], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.has_photo', true);
        $this->withHeaders($this->bearer($owner))->get("/api/v1/chat/groups/{$group}/photo")->assertOk();
        $this->withHeaders($this->bearer($this->practiceOwner()))->getJson("/api/v1/chat/groups/{$group}/photo")->assertNotFound();
    }
}
