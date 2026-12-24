<?php

namespace Tests\Feature\Messaging;

use App\Events\ChatEvent;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\NotificationDelivery;
use App\Services\Messaging\ConversationAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AuthTestHelpers;
use Tests\Support\ChamberTestHelpers;
use Tests\Support\DocumentTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\MessagingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 14: who may talk to whom, sending (idempotent), receipts, unread counts, edit / delete /
 * react / forward / pin, protected attachments, blocks, presence privacy and real-time events.
 */
class MessagingTest extends TestCase
{
    use AuthTestHelpers, ChamberTestHelpers, DocumentTestHelpers, HearingTestHelpers, MessagingTestHelpers, PracticeTestHelpers, RefreshDatabase;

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

    public function test_an_advocate_and_their_client_can_talk_and_strangers_cannot(): void
    {
        $advocate = $this->practiceOwner(['name' => 'Asha Verma']);
        $clientUser = $this->portalUser($this->clientOf($advocate), ['name' => 'Ravi Kumar']);
        $stranger = $this->practiceOwner();

        $conversation = $this->directWith($advocate, $clientUser);
        $this->assertSame($conversation, $this->directWith($clientUser, $advocate), 'one conversation per pair');

        $this->say($advocate, $conversation, 'Please bring the sale deed.')->assertCreated()->assertJsonPath('data.body', 'Please bring the sale deed.');
        $this->withHeaders($this->bearer($clientUser))->getJson('/api/v1/chat/unread')->assertOk()->assertJsonPath('data.messages', 1);

        // Another advocate cannot write to this client, nor read the conversation.
        $this->withHeaders($this->bearer($stranger))->postJson('/api/v1/chat/conversations/direct', ['user' => $clientUser->uuid])
            ->assertForbidden()->assertJsonPath('code', 'messaging_not_allowed');
        $this->withHeaders($this->bearer($stranger))->getJson("/api/v1/chat/conversations/{$conversation}/messages")->assertNotFound();
        // Two clients never talk to each other.
        $otherClient = $this->portalUser($this->clientOf($advocate));
        $this->withHeaders($this->bearer($clientUser))->postJson('/api/v1/chat/conversations/direct', ['user' => $otherClient->uuid])->assertForbidden();
    }

    public function test_a_client_finds_their_responsible_advocate_in_contacts_before_any_case(): void
    {
        $advocate = $this->practiceOwner(['name' => 'Paridhi Ojha']);
        $clientUser = $this->portalUser($this->clientOf($advocate), ['name' => 'Raj Kumar Dubey']);

        $this->withHeaders($this->bearer($clientUser))->getJson('/api/v1/chat/contacts')->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.uuid', $advocate->uuid)
            ->assertJsonPath('data.items.0.relation', 'advocate');
        $this->directWith($clientUser, $advocate);
    }

    public function test_advocates_need_a_shared_chamber(): void
    {
        $a = $this->practiceOwner();
        $b = $this->practiceOwner();
        $this->withHeaders($this->bearer($a))->postJson('/api/v1/chat/conversations/direct', ['user' => $b->uuid])->assertForbidden();

        $this->joinChamber($this->chamberOf($a), user: $b);
        $this->directWith($a, $b);
        $this->withHeaders($this->bearer($a))->getJson('/api/v1/chat/contacts')->assertOk()
            ->assertJsonPath('data.items.0.uuid', $b->uuid)->assertJsonPath('data.items.0.relation', 'chamber');
    }

    public function test_sending_twice_with_the_same_client_message_id_creates_one_message(): void
    {
        $advocate = $this->practiceOwner();
        $clientUser = $this->portalUser($this->clientOf($advocate));
        $conversation = $this->directWith($advocate, $clientUser);
        $id = (string) Str::uuid();

        $first = $this->say($advocate, $conversation, 'Hearing moved', ['client_message_id' => $id])->assertCreated()->json('data.uuid');
        $again = $this->say($advocate, $conversation, 'Hearing moved', ['client_message_id' => $id])->assertOk()->json('data.uuid');
        $this->assertSame($first, $again);
        $this->assertSame(1, Message::query()->where('type', 'text')->count());

        // The same id in another conversation is refused instead of silently reused.
        $other = $this->directWith($advocate, $this->portalUser($this->clientOf($advocate)));
        $this->say($advocate, $other, 'x', ['client_message_id' => $id])->assertStatus(409)->assertJsonPath('code', 'duplicate_client_message_id');
    }

    public function test_read_receipts_unread_counts_and_privacy_switch(): void
    {
        $advocate = $this->practiceOwner();
        $clientUser = $this->portalUser($this->clientOf($advocate));
        $conversation = $this->directWith($advocate, $clientUser);
        $this->say($advocate, $conversation, 'One')->assertCreated();
        $last = $this->say($advocate, $conversation, 'Two')->assertCreated()->json('data.uuid');

        $this->withHeaders($this->bearer($clientUser))->getJson('/api/v1/chat/conversations')->assertOk()
            ->assertJsonPath('data.items.0.unread_count', 2);
        $this->withHeaders($this->bearer($clientUser))->postJson("/api/v1/chat/conversations/{$conversation}/delivered", ['message' => $last])->assertOk();
        $this->withHeaders($this->bearer($clientUser))->postJson("/api/v1/chat/conversations/{$conversation}/read")->assertOk()
            ->assertJsonPath('data.unread_count', 0);

        $items = $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/chat/conversations/{$conversation}/messages")->assertOk()->json('data.items');
        $this->assertSame('read', collect($items)->firstWhere('uuid', $last)['status']);

        // With read receipts off, the client's reading is reported as delivered only.
        $this->withHeaders($this->bearer($clientUser))->putJson('/api/v1/chat/settings', ['read_receipts' => false])->assertOk();
        $next = $this->say($advocate, $conversation, 'Three')->json('data.uuid');
        $this->withHeaders($this->bearer($clientUser))->postJson("/api/v1/chat/conversations/{$conversation}/read")->assertOk();
        $items = $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/chat/conversations/{$conversation}/messages")->json('data.items');
        $this->assertNotSame('read', collect($items)->firstWhere('uuid', $next)['status']);
    }

    public function test_paging_with_before_and_after_cursors(): void
    {
        $advocate = $this->practiceOwner();
        $clientUser = $this->portalUser($this->clientOf($advocate));
        $conversation = $this->directWith($advocate, $clientUser);
        $uuids = collect(range(1, 5))->map(fn ($i) => $this->say($advocate, $conversation, "Message {$i}")->json('data.uuid'));

        $page = $this->withHeaders($this->bearer($clientUser))->getJson("/api/v1/chat/conversations/{$conversation}/messages?limit=2")->assertOk();
        $this->assertSame(['Message 4', 'Message 5'], collect($page->json('data.items'))->pluck('body')->all());
        $older = $this->withHeaders($this->bearer($clientUser))->getJson("/api/v1/chat/conversations/{$conversation}/messages?limit=2&before={$uuids[3]}")->json('data.items');
        $this->assertSame(['Message 2', 'Message 3'], collect($older)->pluck('body')->all());
        $newer = $this->withHeaders($this->bearer($clientUser))->getJson("/api/v1/chat/conversations/{$conversation}/messages?after={$uuids[2]}")->json('data.items');
        $this->assertSame(['Message 4', 'Message 5'], collect($newer)->pluck('body')->all());
    }

    public function test_edit_delete_react_pin_and_reply(): void
    {
        $advocate = $this->practiceOwner();
        $clientUser = $this->portalUser($this->clientOf($advocate));
        $conversation = $this->directWith($advocate, $clientUser);
        $message = $this->say($advocate, $conversation, 'Hearing on Monday')->json('data.uuid');

        $this->withHeaders($this->bearer($advocate))->patchJson("/api/v1/chat/messages/{$message}", ['body' => 'Hearing on Tuesday'])->assertOk()
            ->assertJsonPath('data.edited', true);
        $this->withHeaders($this->bearer($clientUser))->patchJson("/api/v1/chat/messages/{$message}", ['body' => 'x'])->assertForbidden();
        $this->withHeaders($this->bearer($clientUser))->postJson("/api/v1/chat/messages/{$message}/reactions", ['emoji' => '👍'])->assertOk()
            ->assertJsonPath('data.reactions.0.count', 1);
        $this->withHeaders($this->bearer($clientUser))->postJson("/api/v1/chat/messages/{$message}/reactions", ['emoji' => '🦄'])->assertUnprocessable();
        $this->withHeaders($this->bearer($clientUser))->postJson("/api/v1/chat/messages/{$message}/pin")->assertOk()->assertJsonPath('data.pinned', true);
        $this->say($clientUser, $conversation, 'Noted', ['reply_to' => $message])->assertCreated()->assertJsonPath('data.reply_to.uuid', $message);

        // The edit window closes.
        Carbon::setTestNow(now()->addHours(2));
        $this->withHeaders($this->bearer($advocate))->patchJson("/api/v1/chat/messages/{$message}", ['body' => 'Later'])->assertStatus(409);

        $this->withHeaders($this->bearer($clientUser))->deleteJson("/api/v1/chat/messages/{$message}")->assertForbidden();
        $this->withHeaders($this->bearer($advocate))->deleteJson("/api/v1/chat/messages/{$message}")->assertOk();
        $item = collect($this->withHeaders($this->bearer($clientUser))->getJson("/api/v1/chat/conversations/{$conversation}/messages")->json('data.items'))->firstWhere('uuid', $message);
        $this->assertTrue($item['deleted']);
        $this->assertNull($item['body']);
    }

    public function test_attachments_are_validated_private_and_only_for_members(): void
    {
        $advocate = $this->practiceOwner();
        $clientUser = $this->portalUser($this->clientOf($advocate));
        $stranger = $this->practiceOwner();
        $conversation = $this->directWith($advocate, $clientUser);

        $response = $this->withHeaders($this->bearer($advocate))->post("/api/v1/chat/conversations/{$conversation}/messages",
            ['client_message_id' => (string) Str::uuid(), 'files' => [$this->pdfFile('notice.pdf')]], ['Accept' => 'application/json'])->assertCreated();
        $attachment = $response->json('data.attachments.0.uuid');
        $this->assertSame('notice.pdf', $response->json('data.attachments.0.name'));
        $this->assertArrayNotHasKey('path', $response->json('data.attachments.0'));

        $file = MessageAttachment::query()->where('uuid', $attachment)->firstOrFail();
        Storage::disk('documents')->assertExists($file->path);

        $this->withHeaders($this->bearer($clientUser))->get("/api/v1/chat/attachments/{$attachment}")->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->withHeaders($this->bearer($stranger))->getJson("/api/v1/chat/attachments/{$attachment}")->assertNotFound();

        // A renamed executable is refused.
        $fake = UploadedFile::fake()->createWithContent('evil.pdf', 'MZ'.str_repeat("\x00", 200));
        $this->withHeaders($this->bearer($advocate))->post("/api/v1/chat/conversations/{$conversation}/messages",
            ['files' => [$fake]], ['Accept' => 'application/json'])->assertUnprocessable();
    }

    public function test_case_threads_follow_case_access_and_cannot_be_forwarded_out(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate);
        $clientUser = $this->portalUser($client);
        $case = $this->caseOf($advocate, [$client]);
        $outsider = $this->practiceOwner();

        $thread = $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/chat/cases/{$case->uuid}/conversation")->assertOk()
            ->assertJsonPath('data.type', 'case')->json('data.uuid');
        $this->assertSame($thread, $this->withHeaders($this->bearer($clientUser))->postJson("/api/v1/chat/my-cases/{$case->uuid}/conversation")->assertOk()->json('data.uuid'));
        $this->withHeaders($this->bearer($outsider))->postJson("/api/v1/chat/cases/{$case->uuid}/conversation")->assertNotFound();

        $message = $this->say($clientUser, $thread, 'My documents are ready')->assertCreated()->json('data.uuid');
        $direct = $this->directWith($advocate, $clientUser);
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/chat/messages/{$message}/forward", ['conversations' => [$direct]])
            ->assertUnprocessable()->assertJsonPath('code', 'forward_case_restricted');

        // When the client is unlinked from the case, the thread closes for them.
        $case->clients()->detach($client->id);
        $this->withHeaders($this->bearer($clientUser))->getJson("/api/v1/chat/conversations/{$thread}/messages")->assertNotFound();
        $this->assertFalse(app(ConversationAccess::class)->canListen($clientUser, $thread));
    }

    public function test_forwarding_copies_the_message_into_my_other_conversations(): void
    {
        $advocate = $this->practiceOwner();
        $one = $this->portalUser($this->clientOf($advocate));
        $two = $this->portalUser($this->clientOf($advocate));
        $first = $this->directWith($advocate, $one);
        $second = $this->directWith($advocate, $two);
        $message = $this->say($advocate, $first, 'Court timings are 10:30')->json('data.uuid');

        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/chat/messages/{$message}/forward", ['conversations' => [$second]])
            ->assertCreated()->assertJsonPath('data.count', 1);
        $items = $this->withHeaders($this->bearer($two))->getJson("/api/v1/chat/conversations/{$second}/messages")->json('data.items');
        $this->assertTrue(collect($items)->firstWhere('body', 'Court timings are 10:30')['forwarded']);

        // A client cannot forward into a conversation they are not in.
        $this->withHeaders($this->bearer($one))->postJson("/api/v1/chat/messages/{$message}/forward", ['conversations' => [$second]])->assertNotFound();
    }

    public function test_blocking_stops_direct_messages(): void
    {
        $advocate = $this->practiceOwner();
        $clientUser = $this->portalUser($this->clientOf($advocate));
        $conversation = $this->directWith($advocate, $clientUser);

        $this->withHeaders($this->bearer($clientUser))->postJson('/api/v1/chat/blocks', ['user' => $advocate->uuid])->assertCreated();
        $this->say($advocate, $conversation, 'Hello?')->assertForbidden()->assertJsonPath('code', 'messaging_blocked');
        $this->say($clientUser, $conversation, 'Hi')->assertForbidden();
        $this->withHeaders($this->bearer($clientUser))->getJson('/api/v1/chat/blocks')->assertJsonPath('data.items.0.uuid', $advocate->uuid);

        $this->withHeaders($this->bearer($clientUser))->deleteJson("/api/v1/chat/blocks/{$advocate->uuid}")->assertOk();
        $this->say($advocate, $conversation, 'Hello again')->assertCreated();
    }

    public function test_presence_respects_last_seen_privacy(): void
    {
        $advocate = $this->practiceOwner();
        $clientUser = $this->portalUser($this->clientOf($advocate));
        $conversation = $this->directWith($advocate, $clientUser);
        $this->withHeaders($this->bearer($clientUser))->postJson('/api/v1/chat/heartbeat')->assertOk();

        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/chat/conversations/{$conversation}")->assertOk()
            ->assertJsonPath('data.members.1.presence.online', true);

        $this->withHeaders($this->bearer($clientUser))->putJson('/api/v1/chat/settings', ['last_seen_visibility' => 'nobody'])->assertOk();
        $members = $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/chat/conversations/{$conversation}")->json('data.members');
        $this->assertNull(collect($members)->firstWhere('uuid', $clientUser->uuid)['presence']);
    }

    public function test_conversation_settings_pin_mute_archive_and_search(): void
    {
        $advocate = $this->practiceOwner();
        $clientUser = $this->portalUser($this->clientOf($advocate));
        $conversation = $this->directWith($advocate, $clientUser);
        $this->say($clientUser, $conversation, 'Stamp paper purchased')->assertCreated();

        $this->withHeaders($this->bearer($advocate))->patchJson("/api/v1/chat/conversations/{$conversation}/settings", ['pinned' => true, 'mute' => '8h', 'archived' => true])
            ->assertOk()->assertJsonPath('data.pinned', true)->assertJsonPath('data.archived', true);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/chat/conversations')->assertJsonCount(0, 'data.items');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/chat/conversations?filter=archived')->assertJsonCount(1, 'data.items');

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/chat/search?q=stamp')->assertOk()->assertJsonCount(1, 'data.items');
        $this->withHeaders($this->bearer($this->practiceOwner()))->getJson('/api/v1/chat/search?q=stamp')->assertOk()->assertJsonCount(0, 'data.items');

        // A muted, archived conversation stays archived; once unmuted, a new message brings it back.
        $this->say($clientUser, $conversation, 'Any update?')->assertCreated();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/chat/conversations')->assertJsonCount(0, 'data.items');
        $this->withHeaders($this->bearer($advocate))->patchJson("/api/v1/chat/conversations/{$conversation}/settings", ['mute' => null])->assertOk();
        $this->say($clientUser, $conversation, 'Hello?')->assertCreated();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/chat/conversations')->assertJsonCount(1, 'data.items');
    }

    public function test_events_go_to_private_channels_and_push_has_no_message_text(): void
    {
        Event::fake([ChatEvent::class]);
        config(['legalworkspace.notifications.channels.push.enabled' => true]);
        $advocate = $this->practiceOwner(['name' => 'Asha Verma']);
        $clientUser = $this->portalUser($this->clientOf($advocate));
        $conversation = $this->directWith($advocate, $clientUser);

        $this->say($advocate, $conversation, 'Confidential settlement figure')->assertCreated();

        Event::assertDispatched(ChatEvent::class, fn (ChatEvent $e) => $e->channel === 'conversation.'.$conversation && $e->name === 'message.sent');
        Event::assertDispatched(ChatEvent::class, fn (ChatEvent $e) => $e->channel === 'user.'.$clientUser->uuid && $e->name === 'inbox.updated');
        $this->withHeaders($this->bearer($clientUser))->postJson("/api/v1/chat/conversations/{$conversation}/typing")->assertOk();
        Event::assertDispatched(ChatEvent::class, fn (ChatEvent $e) => $e->name === 'typing');

        // No in-app notification row holds the text; push delivery rows never hold it either.
        $this->assertFalse(NotificationDelivery::query()->get()->contains(fn ($d) => str_contains(json_encode($d->toArray()), 'settlement')));
        $this->assertSame(0, $clientUser->notifications()->count());
    }

    public function test_broadcast_channel_authorisation(): void
    {
        $advocate = $this->practiceOwner();
        $clientUser = $this->portalUser($this->clientOf($advocate));
        $conversation = $this->directWith($advocate, $clientUser);
        $access = app(ConversationAccess::class);

        $this->assertTrue($access->canListen($clientUser, $conversation));
        $this->assertFalse($access->canListen($this->practiceOwner(), $conversation));
        $this->assertFalse($access->canListen($clientUser, (string) Str::uuid()));
    }

    public function test_messaging_can_be_switched_off(): void
    {
        config(['legalworkspace.features.messaging' => false]);
        $this->withHeaders($this->bearer($this->practiceOwner()))->getJson('/api/v1/chat/conversations')->assertNotFound();
    }
}
