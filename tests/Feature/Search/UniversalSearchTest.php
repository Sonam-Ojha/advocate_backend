<?php

namespace Tests\Feature\Search;

use App\Enums\DocumentAccessLevel;
use App\Enums\MembershipRole;
use App\Enums\NoteVisibility;
use App\Enums\PlatformRole;
use App\Models\LegalSource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\ChamberTestHelpers;
use Tests\Support\MessagingTestHelpers;
use Tests\Support\NetworkFinanceTestHelpers;
use Tests\Support\Phase15TestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 15 (D5): GET /search goes through each module's access service only. Every test here
 * plants a record that matches the term but belongs to someone else, and proves it never appears.
 */
class UniversalSearchTest extends TestCase
{
    use AuthTestHelpers, BillingTestHelpers, ChamberTestHelpers, MessagingTestHelpers, NetworkFinanceTestHelpers,
        Phase15TestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('documents');
    }

    /** @return array<string, array<string, mixed>> type → group */
    private function searchGroups(array $headers, string $q): array
    {
        $this->app['auth']->forgetGuards();

        return collect($this->withHeaders($headers)->getJson('/api/v1/search?q='.urlencode($q))->assertOk()->json('data.groups'))
            ->keyBy('type')->all();
    }

    /** @return array<int, string> every uuid in the overview */
    private function uuids(array $headers, string $q): array
    {
        return collect($this->searchGroups($headers, $q))->flatMap(fn (array $g) => array_column($g['items'], 'uuid'))->values()->all();
    }

    /** One advocate's practice with a matching record of every practice type. @return array<string, mixed> */
    private function practiceWith(User $owner, string $word): array
    {
        $client = $this->clientOf($owner, ['name' => "{$word} Traders"]);
        $case = $this->caseOf($owner, [$client], ['title' => "{$word} v. State", 'next_hearing_date' => null]);

        return [
            'client' => $client,
            'case' => $case,
            'hearing' => $this->hearingOn($case, ['purpose' => "{$word} evidence"]),
            'task' => $this->taskFor($owner, ['title' => "Draft {$word} reply"], $case),
            'document' => $this->documentOn($case, $owner, ['title' => "{$word} affidavit"]),
            'note' => $this->noteOn($case, $owner, "Spoke to {$word} about the witness"),
        ];
    }

    public function test_search_needs_authentication_and_a_valid_query(): void
    {
        $this->getJson('/api/v1/search?q=ab')->assertUnauthorized();
        $headers = $this->bearer($this->practiceOwner());

        $this->withHeaders($headers)->getJson('/api/v1/search')->assertUnprocessable()
            ->assertJsonValidationErrors(['q' => __('search.errors.query_required')]);
        $this->withHeaders($headers)->getJson('/api/v1/search?q=a')->assertUnprocessable()
            ->assertJsonValidationErrors(['q' => __('search.errors.query_min', ['min' => 2])]);
        $this->withHeaders($headers)->getJson('/api/v1/search?q='.str_repeat('a', 101))->assertUnprocessable()->assertJsonValidationErrors(['q']);
        $this->withHeaders($headers)->getJson('/api/v1/search?q=ab&type=weather')->assertUnprocessable()
            ->assertJsonValidationErrors(['type' => __('search.errors.type')]);
        $this->withHeaders($headers)->getJson('/api/v1/search?q=ab&type=cases&per_page=26')->assertUnprocessable()->assertJsonValidationErrors(['per_page']);
        $this->withHeaders($headers + ['Accept-Language' => 'hi'])->getJson('/api/v1/search?q=a')->assertUnprocessable()
            ->assertJsonValidationErrors(['q' => __('search.errors.query_min', ['min' => 2], 'hi')]);
        $this->withHeaders($headers)->getJson('/api/v1/search?q=ab')->assertOk()->assertJsonPath('data', ['query' => 'ab', 'groups' => []]);
    }

    public function test_an_advocate_finds_their_practice_records_with_links_and_list_fields_only(): void
    {
        $owner = $this->practiceOwner();
        $mine = $this->practiceWith($owner, 'Khanna');

        $groups = $this->searchGroups($this->bearer($owner), 'khanna');
        $this->assertSame(['cases', 'clients', 'hearings', 'tasks', 'documents', 'notes'], array_keys($groups));

        $case = $groups['cases']['items'][0];
        $this->assertSame(['type', 'uuid', 'title', 'subtitle', 'meta', 'link'], array_keys($case));
        $this->assertSame(['type' => 'cases', 'uuid' => $mine['case']->uuid, 'title' => 'Khanna v. State'], Arr::only($case, ['type', 'uuid', 'title']));
        $this->assertSame(['type' => 'case', 'case' => $mine['case']->uuid], $case['link']);
        $this->assertSame(['Khanna Traders'], $case['meta']['clients']);

        $this->assertSame(['type' => 'client', 'client' => $mine['client']->uuid], $groups['clients']['items'][0]['link']);
        $this->assertSame(['type' => 'hearing', 'hearing' => $mine['hearing']->uuid, 'case' => $mine['case']->uuid], $groups['hearings']['items'][0]['link']);
        $this->assertSame(['type' => 'task', 'task' => $mine['task']->uuid], $groups['tasks']['items'][0]['link']);
        $this->assertSame(['type' => 'document', 'document' => $mine['document']->uuid], $groups['documents']['items'][0]['link']);
        $this->assertSame(['type' => 'note', 'note' => $mine['note']->uuid, 'case' => $mine['case']->uuid], $groups['notes']['items'][0]['link']);
        // Hearing notes are private and never searched or returned.
        $this->assertArrayNotHasKey('notes', $groups['hearings']['items'][0]['meta']);
        $this->assertSame(1, $groups['cases']['total']);
    }

    public function test_another_advocates_confidential_records_never_appear(): void
    {
        $owner = $this->practiceOwner();
        $other = $this->practiceOwner();
        $mine = $this->practiceWith($owner, 'Malhotra');
        $theirs = $this->practiceWith($other, 'Malhotra');
        $headers = $this->bearer($owner);

        $found = $this->uuids($headers, 'malhotra');
        foreach ($mine as $key => $record) {
            $this->assertContains($record->uuid, $found, "own {$key}");
        }
        foreach ($theirs as $key => $record) {
            $this->assertNotContains($record->uuid, $found, "other advocate's {$key}");
        }
        foreach (['cases', 'clients', 'hearings', 'tasks', 'documents', 'notes'] as $type) {
            $this->app['auth']->forgetGuards();
            $items = $this->withHeaders($headers)->getJson("/api/v1/search?q=malhotra&type={$type}&per_page=25")->assertOk()->json('data.items');
            $this->assertNotContains($theirs[rtrim($type, 's') === 'case' ? 'case' : rtrim($type, 's')]->uuid, array_column($items, 'uuid'), $type);
            $this->assertCount(1, $items, $type);
        }

        // Another practice named in X-Practice is refused, not searched.
        $this->app['auth']->forgetGuards();
        $this->withHeaders($headers + ['X-Practice' => $this->practiceOf($other)->uuid])->getJson('/api/v1/search?q=malhotra')
            ->assertForbidden()->assertJsonPath('code', 'practice_unavailable');
    }

    public function test_a_chamber_member_without_view_all_sees_only_their_own_cases(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $member = $this->joinChamber($chamber, MembershipRole::Advocate);

        $ownersCase = $this->chamberCase($chamber, $owner, [], ['title' => 'Kapoor v. Union']);
        $membersCase = $this->chamberCase($chamber, $member, [], ['title' => 'Kapoor v. Board']);
        $ownersNote = $this->noteOn($ownersCase, $owner, 'Kapoor settlement offer');
        $ownersDoc = $this->documentOn($ownersCase, $owner, ['title' => 'Kapoor deed']);
        $ownersHearing = $this->hearingOn($ownersCase, ['purpose' => 'Kapoor arguments']);
        $membersDoc = $this->documentOn($membersCase, $member, ['title' => 'Kapoor reply']);

        $found = $this->uuids($this->inPractice($member, $chamber), 'kapoor');
        $this->assertContains($membersCase->uuid, $found);
        $this->assertContains($membersDoc->uuid, $found);
        foreach ([$ownersCase, $ownersNote, $ownersDoc, $ownersHearing] as $record) {
            $this->assertNotContains($record->uuid, $found);
        }

        // The owner (practice.view_all) sees both.
        $ownerFound = $this->uuids($this->inPractice($owner, $chamber), 'kapoor');
        $this->assertContains($ownersCase->uuid, $ownerFound);
        $this->assertContains($membersCase->uuid, $ownerFound);

        // The member's own independent practice does not show chamber records.
        $this->assertNotContains($membersCase->uuid, $this->uuids($this->bearer($member), 'kapoor'));
    }

    public function test_restricted_documents_appear_only_for_their_uploader_and_owners(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $member = $this->joinChamber($chamber, MembershipRole::Advocate);
        $colleague = $this->joinChamber($chamber, MembershipRole::Advocate);
        $case = $this->chamberCase($chamber, $member, [], ['title' => 'Bhatia v. State']);
        $case->team()->attach($colleague->id);
        $restricted = $this->documentOn($case, $member, ['title' => 'Bhatia medical report', 'access_level' => DocumentAccessLevel::Restricted]);
        $open = $this->documentOn($case, $member, ['title' => 'Bhatia petition']);

        $this->assertContains($restricted->uuid, $this->uuids($this->inPractice($member, $chamber), 'bhatia'));
        $this->assertContains($restricted->uuid, $this->uuids($this->inPractice($owner, $chamber), 'bhatia'));
        $colleagueSees = $this->uuids($this->inPractice($colleague, $chamber), 'bhatia');
        $this->assertContains($open->uuid, $colleagueSees);
        $this->assertNotContains($restricted->uuid, $colleagueSees);
    }

    public function test_a_client_sees_only_linked_cases_and_shared_documents(): void
    {
        $owner = $this->practiceOwner();
        $user = $this->makeUser(PlatformRole::Client);
        $client = $this->clientOf($owner, ['name' => 'Gupta family']);
        $client->forceFill(['user_id' => $user->id])->save();
        $case = $this->caseOf($owner, [$client], ['title' => 'Gupta v. Builder', 'next_hearing_date' => null]);
        $hearing = $this->hearingOn($case, ['purpose' => 'Gupta evidence', 'notes' => 'Gupta private strategy']);
        $shared = $this->documentOn($case, $owner, ['title' => 'Gupta agreement'], $client);
        $unshared = $this->documentOn($case, $owner, ['title' => 'Gupta internal memo']);
        $restricted = $this->documentOn($case, $owner, ['title' => 'Gupta restricted', 'access_level' => DocumentAccessLevel::Restricted], $client);
        $note = $this->noteOn($case, $owner, 'Gupta private note');
        $clientNote = $this->noteOn($case, $owner, 'Gupta shared note', NoteVisibility::Client);
        // Another family's case in the same practice.
        $otherCase = $this->caseOf($owner, [$this->clientOf($owner, ['name' => 'Gupta brothers'])], ['title' => 'Gupta v. Bank', 'next_hearing_date' => null]);
        $otherHearing = $this->hearingOn($otherCase, ['purpose' => 'Gupta arguments']);

        $headers = $this->bearer($user);
        $groups = $this->searchGroups($headers, 'gupta');
        $this->assertSame(['cases', 'hearings', 'documents'], array_keys($groups));
        $found = $this->uuids($headers, 'gupta');
        $this->assertContains($case->uuid, $found);
        $this->assertContains($hearing->uuid, $found);
        $this->assertContains($shared->uuid, $found);
        foreach ([$unshared, $restricted, $note, $clientNote, $otherCase, $otherHearing, $client] as $record) {
            $this->assertNotContains($record->uuid, $found);
        }
        // Clients never get the other clients of a case or the archived flag.
        $this->assertArrayNotHasKey('clients', $groups['cases']['items'][0]['meta']);
        // Only a client's types exist.
        foreach (['clients', 'notes', 'tasks', 'advocates', 'library'] as $type) {
            $this->app['auth']->forgetGuards();
            $this->withHeaders($headers)->getJson("/api/v1/search?q=gupta&type={$type}")->assertUnprocessable();
        }
        // Private hearing notes are not searched.
        $this->assertSame([], $this->searchGroups($headers, 'strategy'));
    }

    public function test_the_super_admin_gets_nothing(): void
    {
        $owner = $this->practiceOwner();
        $this->practiceWith($owner, 'Saxena');
        LegalSource::query()->create(['kind' => 'act', 'title' => 'Saxena Act', 'source_url' => 'https://example.test/act', 'text_status' => 'link_only']);
        $headers = $this->bearer($this->superAdmin());

        $this->withHeaders($headers)->getJson('/api/v1/search?q=saxena')->assertOk()->assertJsonPath('data.groups', []);
        $this->withHeaders($headers)->getJson('/api/v1/search?q=saxena&type=cases')->assertUnprocessable();
    }

    public function test_wildcards_are_matched_literally(): void
    {
        $owner = $this->practiceOwner();
        $this->caseOf($owner, [], ['title' => 'Rent of 50% share', 'next_hearing_date' => null]);
        $this->caseOf($owner, [], ['title' => 'Rent of 500 rupees', 'next_hearing_date' => null]);
        $this->caseOf($owner, [], ['title' => 'Plain_case title', 'next_hearing_date' => null]);
        $headers = $this->bearer($owner);

        $titles = fn (string $q) => array_column($this->searchGroups($headers, $q)['cases']['items'] ?? [], 'title');
        $this->assertSame(['Rent of 50% share'], $titles('50%'));
        $this->assertSame(['Plain_case title'], $titles('n_c'));
        $this->assertSame([], $titles('%%'));
        $this->assertSame([], $titles('__'));
    }

    public function test_one_type_is_paginated(): void
    {
        $owner = $this->practiceOwner();
        foreach (range(1, 7) as $i) {
            $this->clientOf($owner, ['name' => "Verma client {$i}"]);
        }
        $headers = $this->bearer($owner);

        $overview = $this->searchGroups($headers, 'verma');
        $this->assertSame(7, $overview['clients']['total']);
        $this->assertCount(5, $overview['clients']['items']);

        $page = $this->withHeaders($headers)->getJson('/api/v1/search?q=verma&type=clients&per_page=3&page=3')->assertOk()->json('data');
        $this->assertSame('verma', $page['query']);
        $this->assertSame('clients', $page['type']);
        $this->assertSame(['page' => 3, 'per_page' => 3, 'total' => 7, 'last_page' => 3], $page['pagination']);
        $this->assertSame(['Verma client 7'], array_column($page['items'], 'title'));
    }

    public function test_search_is_throttled(): void
    {
        config(['legalworkspace.search.per_minute' => 3]);
        $headers = $this->bearer($this->practiceOwner());

        foreach (range(1, 3) as $i) {
            $this->withHeaders($headers)->getJson('/api/v1/search?q=ab')->assertOk();
        }
        $this->withHeaders($headers)->getJson('/api/v1/search?q=ab')->assertStatus(429);
    }

    public function test_read_only_subscription_still_allows_search(): void
    {
        $this->enforceSubscriptions(trial: false);
        $owner = $this->practiceOwner();
        $this->trial($owner, now()->subDay());
        $case = $this->caseOf($owner, [], ['title' => 'Arora v. State', 'next_hearing_date' => null]);

        $this->assertContains($case->uuid, $this->uuids($this->bearer($owner), 'arora'));
    }

    public function test_conversations_and_groups_only_where_the_person_is_a_member(): void
    {
        $owner = $this->practiceOwner();
        $colleague = $this->practiceOwner(['name' => 'Nikhil Rastogi']);
        $stranger = $this->practiceOwner(['name' => 'Rastogi Stranger']);
        $client = $this->clientOf($owner, ['name' => 'Rastogi client']);
        $portal = $this->portalUser($client, ['name' => 'Meena Rastogi']);
        $this->caseOf($owner, [$client], ['title' => 'Rastogi v. Builder', 'next_hearing_date' => null]);

        $direct = $this->directWith($portal, $owner);
        $this->say($portal, $direct, 'Private hello')->assertCreated();
        $this->listProfile($stranger);
        $this->connect($colleague, $stranger);
        $theirs = $this->directWith($colleague, $stranger);
        $group = $this->group($owner, ['name' => 'Rastogi study circle']);
        $otherGroup = $this->group($stranger, ['name' => 'Rastogi secret group', 'visibility' => 'private']);

        $groups = $this->searchGroups($this->bearer($owner), 'rastogi');
        $chats = array_column($groups['chats']['items'], 'uuid');
        $this->assertContains($direct, $chats);
        $this->assertNotContains($theirs, $chats);
        $this->assertSame(['type' => 'chat', 'conversation' => $direct], collect($groups['chats']['items'])->firstWhere('uuid', $direct)['link']);
        $this->assertSame('Meena Rastogi', collect($groups['chats']['items'])->firstWhere('uuid', $direct)['title']);
        $this->assertSame([$group], array_column($groups['groups']['items'], 'uuid'));
        $this->assertNotContains($otherGroup, $this->uuids($this->bearer($owner), 'secret'));
        // No message text anywhere in the results.
        $this->assertStringNotContainsString('Private hello', json_encode($groups));

        // The client finds the conversation with their advocate, nothing else.
        $clientGroups = $this->searchGroups($this->bearer($portal), $owner->name);
        $this->assertSame([$direct], array_column($clientGroups['chats']['items'] ?? [], 'uuid'));
        $this->assertArrayNotHasKey('groups', $clientGroups);
    }

    public function test_a_case_thread_disappears_with_access_to_the_case(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $member = $this->joinChamber($chamber, MembershipRole::Advocate);
        $case = $this->chamberCase($chamber, $member, [], ['title' => 'Chauhan v. Union']);
        $thread = $this->withHeaders($this->inPractice($member, $chamber))->postJson("/api/v1/chat/cases/{$case->uuid}/conversation")
            ->assertOk()->json('data.uuid');

        $this->assertContains($thread, $this->uuids($this->bearer($member), 'chauhan'));
        $case->forceFill(['advocate_id' => $owner->id])->save();
        $this->assertNotContains($thread, $this->uuids($this->bearer($member), 'chauhan'));
    }

    public function test_directory_referrals_posts_and_library(): void
    {
        $owner = $this->practiceOwner();
        $listed = $this->practiceOwner(['name' => 'Advocate Trivedi']);
        $hidden = $this->practiceOwner(['name' => 'Hidden Trivedi']);
        $this->listProfile($listed, ['headline' => 'Civil and property matters']);
        $this->refer($owner, $listed, ['title' => 'Trivedi partition suit'])->assertCreated();
        $outsider = $this->practiceOwner();
        $this->refer($outsider, $listed, ['title' => 'Trivedi other referral'])->assertCreated();
        $this->communityPost($listed, ['title' => 'Trivedi question on limitation'])->assertCreated();
        $act = LegalSource::query()->create(['kind' => 'act', 'title' => 'Trivedi Tenancy Act', 'source_url' => 'https://example.test/act', 'text_status' => 'link_only']);

        $groups = $this->searchGroups($this->bearer($owner), 'trivedi');
        $this->assertSame([$listed->uuid], array_column($groups['advocates']['items'], 'uuid'));
        $this->assertSame(['type' => 'advocate', 'advocate' => $listed->uuid], $groups['advocates']['items'][0]['link']);
        $this->assertSame(['Trivedi partition suit'], array_column($groups['referrals']['items'], 'title'));
        $this->assertSame('sent', $groups['referrals']['items'][0]['meta']['direction']);
        $this->assertSame(['Trivedi question on limitation'], array_column($groups['posts']['items'], 'title'));
        $this->assertSame(['type' => 'library', 'source' => $act->uuid], $groups['library']['items'][0]['link']);
        $this->assertNotContains($hidden->uuid, $this->uuids($this->bearer($owner), 'trivedi'));

        // Switched-off modules return nothing.
        config(['legalworkspace.features.network' => false, 'legalworkspace.features.community' => false, 'legalworkspace.features.ai_assistant' => false]);
        $this->assertSame([], array_intersect(['advocates', 'referrals', 'posts', 'library'], array_keys($this->searchGroups($this->bearer($owner), 'trivedi'))));
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($owner))->getJson('/api/v1/search?q=trivedi&type=advocates')->assertOk()
            ->assertJsonPath('data.items', [])->assertJsonPath('data.pagination.total', 0);
    }
}
