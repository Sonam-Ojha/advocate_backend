<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\SupportTicket;
use App\Models\SupportTicketAttachment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\ContentTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 16 group C: support tickets (user side, admin queue, notes, assignment, statuses, files, statistics). */
class SupportTicketsTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, ContentTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('support');
    }

    /** @return array{0: string, 1: array<string, mixed>} uuid and the response data */
    private function open(User $user, array $overrides = []): array
    {
        $response = $this->as($user)->post('/api/v1/support/tickets', [
            'category' => 'billing',
            'subject' => 'Payment not reflected',
            'message' => 'I paid yesterday but my plan still shows the trial.',
            ...$overrides,
        ], ['Accept' => 'application/json'])->assertCreated();

        return [(string) $response->json('data.uuid'), $response->json('data')];
    }

    public function test_a_user_creates_a_ticket_with_files_and_reads_only_their_own(): void
    {
        $advocate = $this->advocate();
        [$uuid, $data] = $this->open($advocate, ['files' => [
            UploadedFile::fake()->createWithContent('screen.png', $this->pngBytes()),
            UploadedFile::fake()->createWithContent('receipt.pdf', $this->pdfBytes()),
        ]]);
        $this->assertMatchesRegularExpression('/^T-\d{6}$/', $data['number']);
        $this->assertSame('open', $data['status']);
        $this->assertCount(2, $data['messages'][0]['attachments']);
        $this->assertArrayNotHasKey('priority', $data);
        $this->assertStringNotContainsString('tickets/', json_encode($data));

        $attachment = $data['messages'][0]['attachments'][0]['uuid'];
        $download = $this->as($advocate)->get("/api/v1/support/attachments/{$attachment}");
        $download->assertOk();
        $this->assertStringContainsString('no-store', (string) $download->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $download->headers->get('X-Content-Type-Options'));

        // Someone else: 404 for the ticket, its replies and its files.
        $other = $this->client();
        $this->as($other)->getJson("/api/v1/support/tickets/{$uuid}")->assertNotFound();
        $this->as($other)->postJson("/api/v1/support/tickets/{$uuid}/replies", ['message' => 'Hello'])->assertNotFound();
        $this->as($other)->get("/api/v1/support/attachments/{$attachment}", ['Accept' => 'application/json'])->assertNotFound();
        $this->as($other)->getJson('/api/v1/support/tickets')->assertOk()->assertJsonCount(0, 'data.items');
        $this->as($advocate)->getJson('/api/v1/support/tickets')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.number', $data['number']);
    }

    public function test_files_are_validated(): void
    {
        $client = $this->client();
        $this->as($client)->post('/api/v1/support/tickets', [
            'category' => 'technical', 'subject' => 'App crash', 'message' => 'It closes on start.',
            'files' => [UploadedFile::fake()->createWithContent('fake.pdf', 'not a pdf')],
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('files.0');
        $this->as($client)->post('/api/v1/support/tickets', [
            'category' => 'technical', 'subject' => 'App crash', 'message' => 'It closes on start.',
            'files' => [UploadedFile::fake()->createWithContent('notes.txt', 'plain')],
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('files.0');
        $files = array_map(fn (int $i) => UploadedFile::fake()->createWithContent("s{$i}.png", $this->pngBytes()), range(1, 4));
        $this->as($client)->post('/api/v1/support/tickets', [
            'category' => 'technical', 'subject' => 'App crash', 'message' => 'It closes on start.', 'files' => $files,
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('files');
        $this->as($client)->postJson('/api/v1/support/tickets', ['category' => 'nope', 'subject' => '', 'message' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors(['category', 'subject', 'message']);
        $this->assertSame(0, SupportTicket::query()->count());
    }

    public function test_admin_works_a_ticket_and_internal_notes_never_reach_the_user(): void
    {
        $advocate = $this->advocate();
        [$uuid] = $this->open($advocate);
        $agent = $this->adminWith('support_admin');

        $this->asAdmin($agent)->postJson("/api/v1/admin/support/tickets/{$uuid}/notes", ['note' => 'SECRET: checked gateway logs'])
            ->assertCreated()->assertJsonPath('data.messages.1.internal', true);
        $this->asAdmin($agent)->postJson("/api/v1/admin/support/tickets/{$uuid}/assign", ['assignee' => $agent->uuid])->assertOk()
            ->assertJsonPath('data.status', 'assigned')->assertJsonPath('data.assignee.uuid', $agent->uuid);
        $this->asAdmin($agent)->postJson("/api/v1/admin/support/tickets/{$uuid}/replies", ['message' => 'Could you share the receipt number?', 'waiting_for_user' => true])
            ->assertCreated()->assertJsonPath('data.status', 'waiting_for_user');
        $this->assertSame(1, $this->deliveries($advocate, 'support.replied'));

        $show = $this->as($advocate)->getJson("/api/v1/support/tickets/{$uuid}")->assertOk()
            ->assertJsonPath('data.status', 'waiting_for_user')
            ->assertJsonCount(2, 'data.messages')
            ->assertJsonPath('data.messages.1.author', 'support');
        $this->assertStringNotContainsString('SECRET', $show->getContent());
        $this->assertStringNotContainsString($agent->email, $show->getContent());
        $this->assertStringNotContainsString('events', $show->getContent());

        $this->as($advocate)->postJson("/api/v1/support/tickets/{$uuid}/replies", ['message' => 'Receipt 12345'])->assertCreated()
            ->assertJsonPath('data.status', 'in_progress');

        $this->asAdmin($agent)->patchJson("/api/v1/admin/support/tickets/{$uuid}/priority", ['priority' => 'high'])->assertOk()
            ->assertJsonPath('data.priority', 'high');
        $this->asAdmin($agent)->postJson("/api/v1/admin/support/tickets/{$uuid}/status", ['status' => 'resolved', 'reason' => 'Payment applied'])
            ->assertOk()->assertJsonPath('data.status', 'resolved');
        $this->assertSame(1, $this->deliveries($advocate, 'support.status_resolved'));

        $detail = $this->asAdmin($agent)->getJson("/api/v1/admin/support/tickets/{$uuid}")->assertOk()
            ->assertJsonPath('data.requester.uuid', $advocate->uuid)->json('data');
        $types = array_column($detail['events'], 'type');
        foreach (['created', 'internal_note', 'assigned', 'admin_replied', 'user_replied', 'priority_changed', 'status_changed'] as $type) {
            $this->assertContains($type, $types);
        }
        $this->assertNotNull($detail['first_response_at']);
        foreach (['support.note', 'support.assign', 'support.reply', 'support.priority', 'support.status'] as $action) {
            $this->assertSame(1, $this->audited($action), $action);
        }
        $this->assertStringNotContainsString('SECRET', json_encode(AdminAuditLog::query()->get()->toArray()));

        // Resolved: reply refused, rating once, reopen within the window.
        $this->as($advocate)->postJson("/api/v1/support/tickets/{$uuid}/replies", ['message' => 'Thanks'])->assertStatus(409)
            ->assertJsonPath('code', 'ticket_finished');
        $this->as($advocate)->postJson("/api/v1/support/tickets/{$uuid}/rating", ['score' => 6])->assertUnprocessable();
        $this->as($advocate)->postJson("/api/v1/support/tickets/{$uuid}/rating", ['score' => 5, 'comment' => 'Quick help'])->assertOk()
            ->assertJsonPath('data.rating.score', 5)->assertJsonPath('data.can_rate', false);
        $this->as($advocate)->postJson("/api/v1/support/tickets/{$uuid}/rating", ['score' => 4])->assertStatus(409)
            ->assertJsonPath('code', 'ticket_already_rated');
        $this->as($advocate)->postJson("/api/v1/support/tickets/{$uuid}/reopen", ['message' => 'It came back'])->assertOk()
            ->assertJsonPath('data.status', 'assigned');

        $this->travel(config('legalworkspace.content.support.reopen_days') + 1)->days();
        $this->asAdmin($agent)->postJson("/api/v1/admin/support/tickets/{$uuid}/status", ['status' => 'closed'])->assertOk();
        $this->travel(config('legalworkspace.content.support.reopen_days') + 1)->days();
        $this->as($advocate)->postJson("/api/v1/support/tickets/{$uuid}/reopen")->assertStatus(409)
            ->assertJsonPath('code', 'ticket_reopen_expired');
    }

    public function test_assignment_rules_and_notifications(): void
    {
        [$uuid] = $this->open($this->client());
        $lead = $this->adminWith('support_admin');
        $colleague = $this->adminWith(['support.view', 'support.edit']);
        $viewer = $this->adminWith(['support.view']);
        $advocate = $this->advocate();

        $this->asAdmin($lead)->postJson("/api/v1/admin/support/tickets/{$uuid}/assign", ['assignee' => $viewer->uuid])
            ->assertUnprocessable()->assertJsonValidationErrors('assignee');
        $this->asAdmin($lead)->postJson("/api/v1/admin/support/tickets/{$uuid}/assign", ['assignee' => $advocate->uuid])
            ->assertUnprocessable();
        $this->asAdmin($lead)->postJson("/api/v1/admin/support/tickets/{$uuid}/assign", ['assignee' => $colleague->uuid])->assertOk();
        $this->assertSame(1, $this->deliveries($colleague, 'support.assigned'));

        $assignees = array_column($this->asAdmin($lead)->getJson('/api/v1/admin/support/options')->assertOk()->json('data.assignees'), 'uuid');
        $this->assertContains($colleague->uuid, $assignees);
        $this->assertNotContains($viewer->uuid, $assignees);

        // Transfer, then unassign.
        $this->asAdmin($lead)->postJson("/api/v1/admin/support/tickets/{$uuid}/assign", ['assignee' => $lead->uuid])->assertOk()
            ->assertJsonPath('data.assignee.uuid', $lead->uuid);
        $this->asAdmin($lead)->postJson("/api/v1/admin/support/tickets/{$uuid}/assign", ['assignee' => null])->assertOk()
            ->assertJsonPath('data.assignee', null)->assertJsonPath('data.status', 'open');

        // Filters.
        $this->asAdmin($lead)->getJson('/api/v1/admin/support/tickets?unassigned=1')->assertOk()->assertJsonCount(1, 'data.items');
        $this->asAdmin($lead)->getJson("/api/v1/admin/support/tickets?assignee={$colleague->uuid}")->assertOk()->assertJsonCount(0, 'data.items');
        $number = SupportTicket::query()->value('number');
        $this->asAdmin($lead)->getJson('/api/v1/admin/support/tickets?search='.$number)->assertOk()->assertJsonCount(1, 'data.items');
        $this->asAdmin($lead)->getJson('/api/v1/admin/support/tickets?search=payment&category=billing&status=unfinished')->assertOk()
            ->assertJsonCount(1, 'data.items');
        $this->asAdmin($lead)->getJson('/api/v1/admin/support/tickets?search=nothing_like_this')->assertOk()->assertJsonCount(0, 'data.items');
    }

    public function test_permissions_tokens_and_unknown_tickets(): void
    {
        $advocate = $this->advocate();
        [$uuid, $data] = $this->open($advocate, ['files' => [UploadedFile::fake()->createWithContent('screen.png', $this->pngBytes())]]);
        $attachment = $data['messages'][0]['attachments'][0]['uuid'];

        $viewer = $this->adminWith(['support.view']);
        $this->asAdmin($viewer)->getJson("/api/v1/admin/support/tickets/{$uuid}")->assertOk();
        $this->asAdmin($viewer)->get("/api/v1/admin/support/attachments/{$attachment}")->assertOk();
        $this->asAdmin($viewer)->postJson("/api/v1/admin/support/tickets/{$uuid}/replies", ['message' => 'Hi'])->assertForbidden()
            ->assertJsonPath('meta.permission', 'support.edit');
        $this->asAdmin($this->adminWith(['feedback.view']))->getJson('/api/v1/admin/support/tickets')->assertForbidden();
        $this->as($advocate)->getJson('/api/v1/admin/support/tickets')->assertForbidden()->assertJsonPath('code', 'admin_web_only');
        $this->asAdmin($viewer)->getJson('/api/v1/admin/support/tickets/'.fake()->uuid())->assertNotFound();
        $this->asAdmin($this->owner())->postJson("/api/v1/admin/support/tickets/{$uuid}/status", ['status' => 'assigned'])->assertUnprocessable();
        $this->assertSame(1, SupportTicketAttachment::query()->count());
    }

    public function test_response_time_statistics(): void
    {
        $advocate = $this->advocate();
        [$first] = $this->open($advocate);
        [$second] = $this->open($advocate, ['category' => 'technical']);
        $owner = $this->owner();
        $this->travel(2)->hours();
        $this->asAdmin($owner)->postJson("/api/v1/admin/support/tickets/{$first}/replies", ['message' => 'Looking into it'])->assertCreated();
        $this->travel(2)->hours();
        $this->asAdmin($owner)->postJson("/api/v1/admin/support/tickets/{$first}/status", ['status' => 'resolved'])->assertOk();

        $stats = $this->asAdmin($owner)->getJson('/api/v1/admin/support/statistics')->assertOk()->json('data');
        $this->assertSame(2, $stats['totals']['created']);
        $this->assertSame(1, $stats['totals']['open']);
        $this->assertSame(1, $stats['open_now']);
        $this->assertEqualsWithDelta(7200, $stats['totals']['average_first_response_seconds'], 5);
        $this->assertEqualsWithDelta(14400, $stats['totals']['average_resolution_seconds'], 5);
        $billing = collect($stats['by_category'])->firstWhere('category', 'billing');
        $this->assertSame(1, $billing['resolved']);
        $technical = collect($stats['by_category'])->firstWhere('category', 'technical');
        $this->assertNull($technical['average_first_response_seconds']);
        $this->assertNotNull($second);

        $this->asAdmin($owner)->getJson('/api/v1/admin/support/statistics?from=2026-01-10&to=2026-01-01')->assertUnprocessable();
    }
}
