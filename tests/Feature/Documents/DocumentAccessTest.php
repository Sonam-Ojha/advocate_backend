<?php

namespace Tests\Feature\Documents;

use App\Enums\CaseActivityType;
use App\Enums\MembershipRole;
use App\Enums\PlatformRole;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentActivity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AuthTestHelpers;
use Tests\Support\DocumentTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 06: who can open which document (practice, case scope, restricted
 * documents), sharing with the case's clients and the client portal.
 */
class DocumentAccessTest extends TestCase
{
    use AuthTestHelpers, DocumentTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->setUpDocuments();
    }

    private function linkedClient(User $advocate, User $user, array $attributes = []): Client
    {
        $client = $this->clientOf($advocate, $attributes);
        $client->forceFill(['user_id' => $user->id])->save();

        return $client;
    }

    public function test_documents_are_reachable_only_through_cases_in_scope(): void
    {
        $owner = $this->practiceOwner();
        $member = $this->practiceMember($owner);
        $membersCase = $this->caseOf($member);
        $ownersCase = $this->caseOf($owner);
        $stranger = $this->practiceOwner();

        $onMembersCase = $this->uploadOne($this->bearer($member), $membersCase);
        $onOwnersCase = $this->uploadOne($this->bearer($owner), $ownersCase);

        // The owner sees the whole practice; the member only their own cases.
        $this->assertEqualsCanonicalizing([$onMembersCase, $onOwnersCase], array_column($this->withHeaders($this->bearer($owner))->getJson('/api/v1/documents')->assertOk()->json('data.items'), 'uuid'));
        $this->assertSame([$onMembersCase], array_column($this->withHeaders($this->bearer($member))->getJson('/api/v1/documents')->json('data.items'), 'uuid'));

        foreach (['', '/download', '/preview', '/text', '/versions', '/activity'] as $suffix) {
            $this->withHeaders($this->bearer($member))->getJson("/api/v1/documents/{$onOwnersCase}{$suffix}")->assertNotFound();
            $this->withHeaders($this->bearer($stranger))->getJson("/api/v1/documents/{$onMembersCase}{$suffix}")->assertNotFound();
        }
        $this->withHeaders($this->bearer($stranger))->patchJson("/api/v1/documents/{$onMembersCase}", ['title' => 'x'])->assertNotFound();
        $this->withHeaders($this->bearer($stranger))->postJson("/api/v1/documents/{$onMembersCase}/archive")->assertNotFound();
        $this->assertSame([], $this->withHeaders($this->bearer($stranger))->getJson('/api/v1/documents')->json('data.items'));
    }

    public function test_restricted_documents_are_limited_to_their_uploader_and_owners_or_admins(): void
    {
        $owner = $this->practiceOwner();
        $admin = $this->practiceMember($owner, MembershipRole::Admin);
        $member = $this->practiceMember($owner);
        $case = $this->caseOf($member);

        // The owner restricts a document on the member's case: the member no longer sees it.
        $restricted = $this->uploadOne($this->bearer($owner), $case, ['access_level' => 'restricted']);
        $open = $this->uploadOne($this->bearer($owner), $case);

        $this->withHeaders($this->bearer($member))->getJson("/api/v1/documents/{$restricted}")->assertNotFound();
        $this->withHeaders($this->bearer($member))->getJson("/api/v1/documents/{$restricted}/download")->assertNotFound();
        $this->withHeaders($this->bearer($admin))->getJson("/api/v1/documents/{$restricted}")->assertOk()
            ->assertJsonPath('data.document.access_level', 'restricted')
            ->assertJsonPath('data.document.can_change_access', true);

        // The member's own restricted upload stays visible to them.
        $own = $this->uploadOne($this->bearer($member), $case, ['access_level' => 'restricted']);
        $this->withHeaders($this->bearer($member))->getJson("/api/v1/documents/{$own}")->assertOk()
            ->assertJsonPath('data.document.can_change_access', true);

        // Only the uploader or an owner/admin may change who can see a document.
        $this->withHeaders($this->bearer($member))->getJson("/api/v1/documents/{$open}")->assertOk()
            ->assertJsonPath('data.document.can_change_access', false);
        $this->withHeaders($this->bearer($member))->patchJson("/api/v1/documents/{$open}", ['access_level' => 'restricted'])
            ->assertForbidden();
        $this->withHeaders($this->bearer($member))->patchJson("/api/v1/documents/{$open}", ['title' => 'Renamed by member'])
            ->assertOk()->assertJsonPath('data.document.title', 'Renamed by member');

        // The case detail counts only the documents each advocate can open.
        $this->as($this->bearer($member))->getJson("/api/v1/cases/{$case->uuid}")->assertOk()->assertJsonPath('data.counts.documents', 2);
        $this->as($this->bearer($owner))->getJson("/api/v1/cases/{$case->uuid}")->assertOk()->assertJsonPath('data.counts.documents', 3);
    }

    public function test_sharing_with_case_clients_notifies_them_and_opens_the_client_portal(): void
    {
        $owner = $this->practiceOwner();
        $clientUser = $this->makeUser(PlatformRole::Client);
        $client = $this->linkedClient($owner, $clientUser, ['name' => 'Ravi Kumar']);
        $offline = $this->clientOf($owner, ['name' => 'No Portal']);
        $notOnCase = $this->clientOf($owner);
        $case = $this->caseOf($owner, [$client, $offline], ['title' => 'Kumar v. State']);
        $headers = $this->bearer($owner);
        $uuid = $this->uploadOne($headers, $case, ['title' => 'Bail order']);

        // Not shared yet: the client sees nothing.
        $this->withHeaders($this->bearer($clientUser))->getJson("/api/v1/my/documents/{$uuid}")->assertNotFound();
        $this->assertSame([], $this->withHeaders($this->bearer($clientUser))->getJson('/api/v1/my/documents')->json('data.items'));

        // Only clients of this case can be chosen.
        $this->as($headers)->putJson("/api/v1/documents/{$uuid}/shares", ['clients' => [$notOnCase->uuid]])->assertUnprocessable();

        $detail = $this->as($headers)->putJson("/api/v1/documents/{$uuid}/shares", ['clients' => [$client->uuid, $offline->uuid]])
            ->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['Ravi Kumar', 'No Portal'], array_column($detail['document']['shared_with'], 'name'));
        $this->assertEqualsCanonicalizing(
            [['name' => 'Ravi Kumar', 'portal' => true], ['name' => 'No Portal', 'portal' => false]],
            array_map(fn ($c) => ['name' => $c['name'], 'portal' => $c['portal']], $detail['case_clients']),
        );

        // The client user is notified (kind + params only) and the case timeline shows it to the client.
        $notification = $clientUser->notifications()->sole();
        $this->assertSame(['kind' => 'documents.shared', 'params' => ['title' => 'Bail order', 'case' => 'Kumar v. State']], $notification->data);
        $this->assertTrue($case->activities()->where('type', CaseActivityType::DocumentShared->value)->exists());

        $client = $this->bearer($clientUser);
        $this->as($client)->getJson('/api/v1/my/documents')->assertOk()
            ->assertJsonPath('data.items.0.uuid', $uuid)
            ->assertJsonPath('data.items.0.case.title', 'Kumar v. State')
            ->assertJsonPath('data.items.0.file.extension', 'pdf');
        $shown = $this->as($client)->getJson("/api/v1/my/documents/{$uuid}")->assertOk()->json('data');
        foreach (['access_level', 'versions', 'text', 'shared_with', 'description', 'tags'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $shown, $hidden);
        }
        $this->as($client)->get("/api/v1/my/documents/{$uuid}/preview")->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->as($client)->get("/api/v1/my/documents/{$uuid}/download")->assertOk()->assertDownload('Bail order.pdf');

        // The client's case detail lists the shared document; its timeline shows the share, not internal uploads.
        $myCase = $this->as($client)->getJson("/api/v1/my/cases/{$case->uuid}")->assertOk()
            ->assertJsonPath('data.documents.0.uuid', $uuid)->json('data');
        $timeline = array_column($myCase['timeline'], 'type');
        $this->assertContains('document_shared', $timeline);
        $this->assertNotContains('document_added', $timeline);

        // The activity log records the client's view and download.
        $clientActivity = DocumentActivity::query()->where('actor_id', $clientUser->id)->pluck('type')->map->value->all();
        $this->assertEqualsCanonicalizing(['viewed', 'downloaded'], $clientActivity);
        $this->assertSame(['client'], DocumentActivity::query()->where('actor_id', $clientUser->id)->distinct()->pluck('actor_role')->all());

        // Clients cannot use the advocate endpoints.
        $this->as($client)->getJson("/api/v1/documents/{$uuid}")->assertForbidden();
        $this->as($client)->getJson('/api/v1/documents')->assertForbidden();

        // Unsharing removes access at once.
        $this->as($headers)->putJson("/api/v1/documents/{$uuid}/shares", ['clients' => [$offline->uuid]])->assertOk();
        $this->withHeaders($this->bearer($clientUser))->getJson("/api/v1/my/documents/{$uuid}")->assertNotFound();
        $this->withHeaders($this->bearer($clientUser))->get("/api/v1/my/documents/{$uuid}/download")->assertNotFound();
    }

    public function test_restricted_archived_and_unlinked_documents_never_reach_clients(): void
    {
        $owner = $this->practiceOwner();
        $clientUser = $this->makeUser(PlatformRole::Client);
        $client = $this->linkedClient($owner, $clientUser);
        $case = $this->caseOf($owner, [$client]);
        $headers = $this->bearer($owner);

        $restricted = $this->uploadOne($headers, $case, ['access_level' => 'restricted']);
        $this->as($headers)->putJson("/api/v1/documents/{$restricted}/shares", ['clients' => [$client->uuid]])
            ->assertStatus(409)->assertJsonPath('code', 'document_restricted');

        // Restricting a shared document revokes its shares.
        $shared = $this->uploadOne($headers, $case);
        $this->as($headers)->putJson("/api/v1/documents/{$shared}/shares", ['clients' => [$client->uuid]])->assertOk();
        $this->as($headers)->patchJson("/api/v1/documents/{$shared}", ['access_level' => 'restricted'])->assertOk()
            ->assertJsonPath('data.document.shared_with', []);
        $this->withHeaders($this->bearer($clientUser))->getJson("/api/v1/my/documents/{$shared}")->assertNotFound();

        // An archived document is hidden from clients and cannot be shared.
        $archived = $this->uploadOne($headers, $case);
        $this->as($headers)->putJson("/api/v1/documents/{$archived}/shares", ['clients' => [$client->uuid]])->assertOk();
        $this->withHeaders($this->bearer($clientUser))->getJson("/api/v1/my/documents/{$archived}")->assertOk();
        $this->as($headers)->postJson("/api/v1/documents/{$archived}/archive")->assertOk();
        $this->withHeaders($this->bearer($clientUser))->getJson("/api/v1/my/documents/{$archived}")->assertNotFound();
        $this->as($headers)->putJson("/api/v1/documents/{$archived}/shares", ['clients' => [$client->uuid]])->assertStatus(409);

        // Another client account sees none of it.
        $other = $this->makeUser(PlatformRole::Client);
        $this->assertSame([], $this->withHeaders($this->bearer($other))->getJson('/api/v1/my/documents')->json('data.items'));

        // Unlinking the client record (user_id cleared) ends access.
        $open = $this->uploadOne($headers, $case);
        $this->as($headers)->putJson("/api/v1/documents/{$open}/shares", ['clients' => [$client->uuid]])->assertOk();
        $client->forceFill(['user_id' => null])->save();
        $this->withHeaders($this->bearer($clientUser))->getJson("/api/v1/my/documents/{$open}")->assertNotFound();
    }

    public function test_client_dashboard_counts_shared_documents(): void
    {
        $owner = $this->practiceOwner();
        $clientUser = $this->makeUser(PlatformRole::Client);
        $client = $this->linkedClient($owner, $clientUser);
        $case = $this->caseOf($owner, [$client], ['title' => 'Mehta v. Union']);
        $headers = $this->bearer($owner);

        $shared = $this->uploadOne($headers, $case, ['title' => 'Notice copy', 'category' => 'notice']);
        $this->uploadOne($headers, $case, ['title' => 'Internal draft']);
        $this->as($headers)->putJson("/api/v1/documents/{$shared}/shares", ['clients' => [$client->uuid]])->assertOk();

        $widget = $this->withHeaders($this->bearer($clientUser))->getJson('/api/v1/dashboard/client')->assertOk()->json('data.widgets.documents');
        $this->assertSame('ready', $widget['status']);
        $this->assertSame(1, $widget['data']['total']);
        $this->assertSame('Notice copy', $widget['data']['recent'][0]['title']);
        $this->assertSame('notice', $widget['data']['recent'][0]['category']);
        $this->assertSame('Mehta v. Union', $widget['data']['recent'][0]['case']['title']);
    }

    public function test_advocate_dashboard_counts_documents_in_scope(): void
    {
        $owner = $this->practiceOwner();
        $member = $this->practiceMember($owner);
        $clientRecord = $this->clientOf($owner);
        $case = $this->caseOf($owner, [$clientRecord]);
        $headers = $this->bearer($owner);

        $this->travel(-10)->days();
        $old = $this->uploadOne($headers, $case, ['title' => 'Old petition']);
        $this->travelBack();
        $new = $this->uploadOne($headers, $case, ['title' => 'New affidavit']);
        $archived = $this->uploadOne($headers, $case, ['title' => 'Archived']);
        $this->as($headers)->postJson("/api/v1/documents/{$archived}/archive")->assertOk();
        $this->as($headers)->putJson("/api/v1/documents/{$old}/shares", ['clients' => [$clientRecord->uuid]])->assertOk();

        $dashboard = $this->withHeaders($this->bearer($owner))->getJson('/api/v1/dashboard/advocate')->assertOk()->json('data');
        $widget = $dashboard['widgets']['documents'];
        $this->assertSame('ready', $widget['status']);
        $this->assertSame(['total' => 2, 'this_week' => 1, 'shared' => 1], array_intersect_key($widget['data'], array_flip(['total', 'this_week', 'shared'])));
        $this->assertSame([$new, $old], array_column($widget['data']['recent'], 'uuid'));
        $this->assertSame('pdf', $widget['data']['recent'][0]['extension']);
        $this->assertTrue(collect($dashboard['quick_actions'])->firstWhere('key', 'upload_document')['available']);

        // The member's dashboard does not count the owner's case.
        $this->assertSame(0, $this->withHeaders($this->bearer($member))->getJson('/api/v1/dashboard/advocate')->json('data.widgets.documents.data.total'));
        $this->assertSame(3, Document::query()->count());
    }
}
