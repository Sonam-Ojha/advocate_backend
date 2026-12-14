<?php

namespace Tests\Feature\Admin;

use App\Models\Announcement;
use App\Models\AnnouncementReceipt;
use App\Services\Announcements\AnnouncementAudience;
use App\Services\Announcements\Announcements;
use App\Services\Announcements\SendAnnouncementNotifications;
use App\Services\Notifications\Notifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\ContentTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 16 group C: announcements (admin CRUD, preview, publish, audience, receipts, notifications). */
class AnnouncementsTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, ContentTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    /** @param  array<string, mixed>  $overrides */
    private function draft(array $overrides = []): string
    {
        $response = $this->asAdmin($this->owner())->postJson('/api/v1/admin/announcements', [
            'type' => 'feature',
            'priority' => 'normal',
            'title_en' => 'Court tracker improvements',
            'title_hi' => 'कोर्ट ट्रैकर में सुधार',
            'body_en' => 'The court board now refreshes faster.',
            'body_hi' => 'कोर्ट बोर्ड अब तेज़ी से अपडेट होता है।',
            'audience_roles' => ['advocate', 'client'],
            ...$overrides,
        ])->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.state', 'draft');

        return (string) $response->json('data.uuid');
    }

    private function publish(string $uuid): void
    {
        $this->asAdmin($this->owner())->postJson("/api/v1/admin/announcements/{$uuid}/publish")->assertOk()
            ->assertJsonPath('data.status', 'published');
    }

    public function test_admin_creates_previews_publishes_and_the_audience_reads_it_in_their_language(): void
    {
        $advocate = $this->advocate();
        $client = $this->client();
        $uuid = $this->draft(['notify' => true, 'requires_acknowledgement' => true]);
        $this->assertSame(1, $this->audited('announcements.create'));

        // Drafts are never shown to users.
        $this->as($advocate)->getJson('/api/v1/announcements')->assertOk()->assertJsonCount(0, 'data.items');

        $this->asAdmin($this->owner())->getJson("/api/v1/admin/announcements/{$uuid}/preview")->assertOk()
            ->assertJsonPath('data.locales.en.title', 'Court tracker improvements')
            ->assertJsonPath('data.locales.hi.title', 'कोर्ट ट्रैकर में सुधार')
            ->assertJsonPath('data.locales.hi.content_locale', 'hi')
            ->assertJsonPath('data.audience_estimate', 2);

        $this->publish($uuid);
        $this->assertSame(1, $this->audited('announcements.publish'));
        $this->assertSame(1, $this->deliveries($advocate, 'announcements.published'));
        $this->assertSame(1, $this->deliveries($client, 'announcements.published'));

        $this->as($advocate)->getJson('/api/v1/announcements')->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.title', 'Court tracker improvements')
            ->assertJsonPath('data.items.0.requires_acknowledgement', true)
            ->assertJsonMissingPath('data.items.0.audience');
        $this->as($client)->getJson('/api/v1/announcements', ['X-Locale' => 'hi'])->assertOk()
            ->assertJsonPath('data.items.0.title', 'कोर्ट ट्रैकर में सुधार')
            ->assertJsonPath('data.items.0.body', 'कोर्ट बोर्ड अब तेज़ी से अपडेट होता है।')
            ->assertJsonPath('data.items.0.content_locale', 'hi');

        // A second publish is refused; editing works; deleting a published one is refused (archive instead).
        $this->asAdmin($this->owner())->postJson("/api/v1/admin/announcements/{$uuid}/publish")->assertStatus(409)
            ->assertJsonPath('code', 'announcement_not_draft');
        $this->asAdmin($this->owner())->patchJson("/api/v1/admin/announcements/{$uuid}", ['priority' => 'high'])->assertOk()
            ->assertJsonPath('data.priority', 'high');
        $this->asAdmin($this->owner())->deleteJson("/api/v1/admin/announcements/{$uuid}")->assertStatus(409);
        $this->asAdmin($this->owner())->postJson("/api/v1/admin/announcements/{$uuid}/archive")->assertOk()
            ->assertJsonPath('data.state', 'archived');
        $this->as($advocate)->getJson('/api/v1/announcements')->assertOk()->assertJsonCount(0, 'data.items');
        $this->asAdmin($this->owner())->patchJson("/api/v1/admin/announcements/{$uuid}", ['priority' => 'low'])->assertStatus(409)
            ->assertJsonPath('code', 'announcement_archived');
    }

    public function test_a_client_never_gets_an_advocate_only_announcement_and_filters_narrow_the_advocates(): void
    {
        $plan = $this->billingPlan();
        $onPlan = $this->advocate(verified: true);
        $this->subscribe($onPlan, $plan);
        $verifiedNoPlan = $this->advocate(verified: true);
        $unverifiedOnPlan = $this->advocate();
        $this->subscribe($unverifiedOnPlan, $plan);
        $client = $this->client();

        $advocatesOnly = $this->draft(['audience_roles' => ['advocate'], 'notify' => true]);
        $this->publish($advocatesOnly);
        $narrow = $this->draft(['audience_roles' => ['advocate'], 'audience_plans' => [$plan->uuid], 'verified_only' => true]);
        $this->publish($narrow);

        $this->as($client)->getJson('/api/v1/announcements')->assertOk()->assertJsonCount(0, 'data.items');
        $this->as($client)->postJson("/api/v1/announcements/{$advocatesOnly}/seen")->assertNotFound();
        $this->assertSame(0, $this->deliveries($client, 'announcements.published'));
        $this->assertSame(1, $this->deliveries($unverifiedOnPlan, 'announcements.published'));

        $this->as($onPlan)->getJson('/api/v1/announcements')->assertOk()->assertJsonCount(2, 'data.items');
        $this->as($verifiedNoPlan)->getJson('/api/v1/announcements')->assertOk()->assertJsonCount(1, 'data.items');
        $this->as($unverifiedOnPlan)->getJson('/api/v1/announcements')->assertOk()->assertJsonCount(1, 'data.items');
        $this->as($unverifiedOnPlan)->postJson("/api/v1/announcements/{$narrow}/seen")->assertNotFound();

        $this->asAdmin($this->owner())->getJson("/api/v1/admin/announcements/{$narrow}/stats")->assertOk()
            ->assertJsonPath('data.audience_estimate', 1);
        $this->asAdmin($this->owner())->getJson("/api/v1/admin/announcements/{$narrow}")->assertOk()
            ->assertJsonPath('data.audience.plans.0.uuid', $plan->uuid)
            ->assertJsonPath('data.audience.verified_only', true);
    }

    public function test_dates_decide_visibility_and_scheduled_notifications_wait_for_the_start(): void
    {
        $advocate = $this->advocate();
        $scheduled = $this->draft(['starts_at' => now()->addDay()->toIso8601String(), 'audience_roles' => ['advocate']]);
        $this->publish($scheduled);
        $this->asAdmin($this->owner())->getJson("/api/v1/admin/announcements/{$scheduled}")->assertJsonPath('data.state', 'scheduled');
        $this->as($advocate)->getJson('/api/v1/announcements')->assertOk()->assertJsonCount(0, 'data.items');

        $ended = $this->draft(['starts_at' => now()->subDays(3)->toIso8601String(), 'ends_at' => now()->subDay()->toIso8601String()]);
        $this->asAdmin($this->owner())->postJson("/api/v1/admin/announcements/{$ended}/publish")->assertStatus(422)
            ->assertJsonPath('code', 'announcement_ended');
        $this->asAdmin($this->owner())->postJson('/api/v1/admin/announcements', [
            'type' => 'event', 'title_en' => 'Webinar', 'body_en' => 'Join us.', 'audience_roles' => ['client'],
            'starts_at' => now()->addDays(2)->toIso8601String(), 'ends_at' => now()->addDay()->toIso8601String(),
        ])->assertUnprocessable()->assertJsonValidationErrors('ends_at');

        // A scheduled announcement with notify queues the job for its start time.
        Queue::fake();
        $later = $this->draft(['notify' => true, 'starts_at' => now()->addHours(5)->toIso8601String()]);
        $this->publish($later);
        Queue::assertPushed(SendAnnouncementNotifications::class, fn ($job) => $job->delay !== null);
        // Running it before the start sends nothing.
        (new SendAnnouncementNotifications(Announcement::query()->where('uuid', $later)->value('id')))->handle(
            app(Announcements::class), app(AnnouncementAudience::class),
            app(Notifier::class));
        $this->assertSame(0, $this->deliveries($advocate, 'announcements.published'));
    }

    public function test_receipts_seen_acknowledge_dismiss_and_statistics(): void
    {
        $advocate = $this->advocate();
        $ack = $this->draft(['requires_acknowledgement' => true, 'priority' => 'critical']);
        $this->publish($ack);
        $fixed = $this->draft(['dismissible' => false, 'title_en' => 'Fixed notice']);
        $this->publish($fixed);

        $this->as($advocate)->getJson('/api/v1/announcements')->assertOk()
            ->assertJsonPath('data.items.0.uuid', $ack)->assertJsonPath('data.items.0.priority', 'critical');
        $this->as($advocate)->postJson("/api/v1/announcements/{$ack}/seen")->assertOk()->assertJsonPath('data.acknowledged_at', null);
        $this->as($advocate)->postJson("/api/v1/announcements/{$ack}/dismiss")->assertStatus(409)
            ->assertJsonPath('code', 'announcement_acknowledge_first');
        $this->as($advocate)->postJson("/api/v1/announcements/{$fixed}/acknowledge")->assertStatus(409);
        $this->as($advocate)->postJson("/api/v1/announcements/{$fixed}/dismiss")->assertStatus(409)
            ->assertJsonPath('code', 'announcement_not_dismissible');
        $this->as($advocate)->postJson("/api/v1/announcements/{$ack}/acknowledge")->assertOk();
        $this->as($advocate)->postJson("/api/v1/announcements/{$ack}/dismiss")->assertOk();
        $this->as($advocate)->getJson('/api/v1/announcements')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.uuid', $fixed);

        $this->asAdmin($this->owner())->getJson("/api/v1/admin/announcements/{$ack}/stats")->assertOk()
            ->assertJsonPath('data.seen', 1)->assertJsonPath('data.acknowledged', 1)->assertJsonPath('data.dismissed', 1);
        $this->assertSame(1, AnnouncementReceipt::query()->count());
    }

    public function test_notifications_are_sent_in_chunks_once_per_user(): void
    {
        config(['legalworkspace.content.announcements.notify_chunk' => 2]);
        $people = [$this->advocate(), $this->advocate(), $this->advocate(), $this->client(), $this->client()];
        $uuid = $this->draft(['notify' => true]);
        $this->publish($uuid);
        foreach ($people as $person) {
            $this->assertSame(1, $this->deliveries($person, 'announcements.published'));
        }
        // Running the job again sends nothing new (one delivery per event, user and channel).
        SendAnnouncementNotifications::dispatchSync(Announcement::query()->where('uuid', $uuid)->value('id'));
        foreach ($people as $person) {
            $this->assertSame(1, $this->deliveries($person, 'announcements.published'));
        }
        $this->assertSame(0, $this->deliveries($this->owner(), 'announcements.published'));
    }

    public function test_permissions_tokens_reauth_validation_and_drafts_only_deletion(): void
    {
        $uuid = $this->draft();
        $viewer = $this->adminWith(['announcements.view']);
        $this->asAdmin($viewer)->getJson('/api/v1/admin/announcements')->assertOk()->assertJsonPath('data.items.0.uuid', $uuid);
        $this->asAdmin($viewer)->postJson('/api/v1/admin/announcements', [])->assertForbidden()
            ->assertJsonPath('code', 'permission_denied')->assertJsonPath('meta.permission', 'announcements.create');
        $this->asAdmin($viewer)->deleteJson("/api/v1/admin/announcements/{$uuid}")->assertForbidden()
            ->assertJsonPath('meta.permission', 'announcements.delete');

        $editor = $this->adminWith(['announcements.view', 'announcements.edit']);
        $this->asAdmin($editor, reauth: false)->postJson("/api/v1/admin/announcements/{$uuid}/publish")->assertForbidden()
            ->assertJsonPath('code', 'reauth_required');

        $advocate = $this->advocate();
        $this->as($advocate)->getJson('/api/v1/admin/announcements')->assertForbidden()->assertJsonPath('code', 'admin_web_only');
        $this->withHeaders($this->bearer($this->owner()))->getJson('/api/v1/announcements')->assertForbidden();

        $this->asAdmin($this->owner())->postJson('/api/v1/admin/announcements', [
            'type' => 'unknown', 'title_en' => '', 'body_en' => '', 'audience_roles' => ['super_admin'], 'audience_plans' => ['not-a-uuid'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['type', 'title_en', 'body_en', 'audience_roles.0', 'audience_plans.0']);

        $this->asAdmin($this->owner())->getJson('/api/v1/admin/announcements/'.fake()->uuid())->assertNotFound();
        $this->asAdmin($this->adminWith(['announcements.delete']))->deleteJson("/api/v1/admin/announcements/{$uuid}")->assertOk();
        $this->assertSame(1, $this->audited('announcements.delete'));
        $this->assertDatabaseMissing('announcements', ['uuid' => $uuid]);
    }
}
