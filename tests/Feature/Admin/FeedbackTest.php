<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\NotificationDelivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\ContentTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 16 group C: feedback and feature requests (user side, admin triage, duplicates, history, notifications). */
class FeedbackTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, ContentTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    private function submit(User $user, string $title = 'Export hearings to calendar'): string
    {
        return (string) $this->as($user)->postJson('/api/v1/feedback', [
            'type' => 'feature_request',
            'category' => 'hearings',
            'title' => $title,
            'description' => 'I would like an .ics export of my hearing calendar.',
        ])->assertCreated()->assertJsonPath('data.status', 'new')->json('data.uuid');
    }

    public function test_users_submit_and_see_only_their_own_feedback(): void
    {
        $advocate = $this->advocate();
        $client = $this->client();
        $uuid = $this->submit($advocate);
        $this->submit($client, 'Larger text on the fees page');

        $this->as($advocate)->getJson('/api/v1/feedback')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.uuid', $uuid)->assertJsonPath('data.options.types.1', 'feature_request');
        $this->as($client)->getJson("/api/v1/feedback/{$uuid}")->assertNotFound();
        $this->as($advocate)->postJson('/api/v1/feedback', ['type' => 'wish', 'category' => 'hearings', 'title' => '', 'description' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors(['type', 'title', 'description']);
        $this->withHeaders($this->bearer($this->owner()))->postJson('/api/v1/feedback', [])->assertForbidden();
    }

    public function test_admin_triages_responds_and_the_user_is_told_without_internal_notes(): void
    {
        $advocate = $this->advocate();
        $uuid = $this->submit($advocate);
        $triage = $this->adminWith(['feedback.view', 'feedback.edit']);

        $this->asAdmin($triage)->patchJson("/api/v1/admin/feedback/{$uuid}", [
            'status' => 'planned', 'priority' => 'high', 'internal_note' => 'SECRET roadmap Q3',
            'admin_response' => 'Good idea. We plan to add this.',
        ])->assertOk()->assertJsonPath('data.status', 'planned')->assertJsonPath('data.internal_note', 'SECRET roadmap Q3');
        $this->assertSame(1, $this->deliveries($advocate, 'feedback.responded'));
        $this->assertSame(0, $this->deliveries($advocate, 'feedback.status_planned'));

        $this->asAdmin($triage)->patchJson("/api/v1/admin/feedback/{$uuid}", ['status' => 'in_development'])->assertOk();
        $this->assertSame(1, $this->deliveries($advocate, 'feedback.status_in_development'));
        // Priority or note changes alone do not notify.
        $this->asAdmin($triage)->patchJson("/api/v1/admin/feedback/{$uuid}", ['priority' => 'low', 'internal_note' => 'SECRET 2'])->assertOk();
        $this->assertSame(2, NotificationDelivery::query()->where('user_id', $advocate->id)->where('channel', 'in_app')->count());

        $mine = $this->as($advocate)->getJson("/api/v1/feedback/{$uuid}")->assertOk()
            ->assertJsonPath('data.status', 'in_development')
            ->assertJsonPath('data.admin_response', 'Good idea. We plan to add this.');
        $this->assertStringNotContainsString('SECRET', $mine->getContent());
        $this->assertStringNotContainsString('priority', $mine->getContent());

        $history = $this->asAdmin($triage)->getJson("/api/v1/admin/feedback/{$uuid}/history")->assertOk()->json('data.items');
        $types = array_column($history, 'type');
        foreach (['created', 'status_changed', 'priority_changed', 'responded', 'note_updated'] as $type) {
            $this->assertContains($type, $types);
        }
        $this->assertSame(3, $this->audited('feedback.update'));
        $this->assertStringNotContainsString('SECRET', json_encode(AdminAuditLog::query()->get()->toArray()));
        $this->assertStringNotContainsString('SECRET', json_encode($history));
    }

    public function test_duplicates_link_to_the_root_and_are_hidden_from_other_users(): void
    {
        $first = $this->submit($this->advocate(), 'Calendar export');
        $owner = $this->advocate();
        $second = $this->submit($owner, 'ICS export please');
        $third = $this->submit($this->client(), 'Sync hearings with Google Calendar');
        $admin = $this->adminWith(['feedback.view', 'feedback.edit']);

        $this->asAdmin($admin)->postJson("/api/v1/admin/feedback/{$third}/duplicate", ['duplicate_of' => $second])->assertOk()
            ->assertJsonPath('data.duplicate_of.uuid', $second);
        $this->asAdmin($admin)->postJson("/api/v1/admin/feedback/{$second}/duplicate", ['duplicate_of' => $first])->assertOk();
        // The item that pointed at $second now points at the root.
        $this->asAdmin($admin)->getJson("/api/v1/admin/feedback/{$third}")->assertOk()->assertJsonPath('data.duplicate_of.uuid', $first);
        $this->asAdmin($admin)->getJson("/api/v1/admin/feedback/{$first}")->assertOk()->assertJsonPath('data.duplicates_count', 2);
        $this->asAdmin($admin)->postJson("/api/v1/admin/feedback/{$first}/duplicate", ['duplicate_of' => $first])->assertUnprocessable();
        $this->asAdmin($admin)->postJson("/api/v1/admin/feedback/{$first}/duplicate", ['duplicate_of' => fake()->uuid()])->assertUnprocessable();
        $this->asAdmin($admin)->getJson('/api/v1/admin/feedback?duplicates=exclude')->assertOk()->assertJsonCount(1, 'data.items');
        $this->asAdmin($admin)->getJson('/api/v1/admin/feedback?search=export%20please')->assertOk()->assertJsonCount(1, 'data.items');
        $this->assertSame(2, $this->audited('feedback.duplicate'));

        $mine = $this->as($owner)->getJson("/api/v1/feedback/{$second}")->assertOk()->assertJsonPath('data.is_duplicate', true);
        $this->assertStringNotContainsString($first, $mine->getContent());
        $this->assertStringNotContainsString('Calendar export', $mine->getContent());

        $this->asAdmin($admin)->postJson("/api/v1/admin/feedback/{$second}/duplicate", ['duplicate_of' => null])->assertOk()
            ->assertJsonPath('data.duplicate_of', null);
    }

    public function test_permissions_and_tokens(): void
    {
        $uuid = $this->submit($this->advocate());
        $viewer = $this->adminWith(['feedback.view']);
        $this->asAdmin($viewer)->getJson('/api/v1/admin/feedback')->assertOk()->assertJsonCount(1, 'data.items');
        $this->asAdmin($viewer)->patchJson("/api/v1/admin/feedback/{$uuid}", ['status' => 'rejected'])->assertForbidden()
            ->assertJsonPath('meta.permission', 'feedback.edit');
        $this->asAdmin($this->adminWith(['support.view']))->getJson('/api/v1/admin/feedback')->assertForbidden();
        $this->as($this->advocate())->getJson('/api/v1/admin/feedback')->assertForbidden()->assertJsonPath('code', 'admin_web_only');
        $this->asAdmin($this->owner())->patchJson("/api/v1/admin/feedback/{$uuid}", ['status' => 'shipped'])->assertUnprocessable();
        $this->asAdmin($this->owner())->getJson('/api/v1/admin/feedback/'.fake()->uuid())->assertNotFound();
    }
}
