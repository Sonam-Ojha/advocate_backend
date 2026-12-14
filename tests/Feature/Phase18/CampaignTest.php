<?php

namespace Tests\Feature\Phase18;

use App\Enums\AdvocateVerificationStatus;
use App\Models\AdminAuditLog;
use App\Models\AdvocateProfile;
use App\Models\NotificationCampaign;
use App\Models\NotificationDelivery;
use App\Models\NotificationPreference;
use App\Models\PushToken;
use App\Models\User;
use App\Services\Platform\Campaigns\Campaigns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PeopleTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 18 stage 3 (docs/PHASE_18_PLAN.md D9): notification campaigns, templates, audiences, emergency, scheduling, reports. */
class CampaignTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, PeopleTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        config([
            'legalworkspace.notifications.channels.push' => ['enabled' => true, 'provider' => 'expo', 'expo_access_token' => null],
            'legalworkspace.notifications.defaults.push' => true,
        ]);
        Http::fake(['exp.host/*' => Http::response(['data' => [['status' => 'ok', 'id' => 'ticket-1']]])]);
    }

    private function sender(): User
    {
        return $this->adminWith(['notifications.view', 'notifications.create', 'notifications.send']);
    }

    private function withDevice(User $user): User
    {
        PushToken::query()->create(['user_id' => $user->id, 'token' => 'ExponentPushToken['.bin2hex(random_bytes(6)).']', 'platform' => 'android']);

        return $user;
    }

    /** @return array<string, mixed> */
    private function draft(User $admin, array $fields = []): array
    {
        return $this->asAdmin($admin)->postJson('/api/v1/admin/campaigns', [
            'title_en' => 'Scheduled downtime', 'title_hi' => 'निर्धारित रखरखाव',
            'body_en' => 'The service pauses on Sunday 2 AM.', 'body_hi' => 'सेवा रविवार 2 बजे रुकेगी।',
            'audience' => 'all', 'channels' => ['in_app', 'push'], ...$fields,
        ])->assertCreated()->json('data');
    }

    public function test_a_campaign_reaches_its_audience_in_each_persons_language_and_reports_deliveries(): void
    {
        $advocate = $this->withDevice($this->practiceOwner(['preferred_locale' => 'hi']));
        $client = $this->withDevice($this->clientAccount());
        $optedOut = $this->withDevice($this->practiceOwner());
        NotificationPreference::query()->create(['user_id' => $optedOut->id, 'category' => 'account_updates', 'channel' => 'push', 'enabled' => false]);
        $suspended = $this->practiceOwner(['status' => 'suspended']);
        $admin = $this->sender();

        $draft = $this->draft($admin);
        $this->assertSame(['in_app', 'push'], $draft['channels']);
        $this->assertSame(['advocates' => 2, 'clients' => 1, 'total' => 3], $draft['audience_counts']);

        // Sending needs re-auth; a template-less draft without text is refused.
        $this->asAdmin($admin, reauth: false)->postJson("/api/v1/admin/campaigns/{$draft['uuid']}/send", ['reason' => 'Downtime notice'])
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $sent = $this->asAdmin($admin)->postJson("/api/v1/admin/campaigns/{$draft['uuid']}/send", ['reason' => 'Downtime notice'])->assertOk()
            ->assertJsonPath('data.status', 'sent')->assertJsonPath('data.recipients_count', 3)->json('data');
        $this->assertSame(3, $sent['report']['channels']['in_app']['sent']);
        $this->assertSame(2, $sent['report']['channels']['push']['sent']); // the opted-out advocate gets no push
        $this->assertSame(0, NotificationDelivery::query()->where('user_id', $suspended->id)->count());
        Http::assertSent(fn ($r) => $r[0]['title'] === 'निर्धारित रखरखाव' || $r[0]['title'] === 'Scheduled downtime');
        Http::assertSent(fn ($r) => $r[0]['title'] === 'निर्धारित रखरखाव');

        // Notifications and delivery rows keep only the campaign uuid; the list renders the text in the reader's language.
        $row = NotificationDelivery::query()->where('user_id', $advocate->id)->where('channel', 'in_app')->sole();
        $this->assertSame(['campaign' => $draft['uuid']], $row->params);
        $this->assertStringNotContainsString('downtime', json_encode($advocate->notifications()->sole()->data));
        $this->app['auth']->forgetGuards();
        $this->withHeaders([...$this->bearer($advocate), 'X-Locale' => 'hi'])->getJson('/api/v1/account/notifications')->assertOk()
            ->assertJsonPath('data.0.title', 'निर्धारित रखरखाव')->assertJsonPath('data.0.link', ['type' => 'campaign', 'campaign' => $draft['uuid']]);
        $this->app['auth']->forgetGuards();
        $this->withHeaders([...$this->bearer($client), 'X-Locale' => 'en'])->getJson('/api/v1/account/notifications')->assertJsonPath('data.0.body', 'The service pauses on Sunday 2 AM.');

        // A retried job sends nothing twice; a sent campaign cannot change.
        $campaign = NotificationCampaign::query()->where('uuid', $draft['uuid'])->sole();
        $campaign->forceFill(['status' => 'sending'])->save();
        app(Campaigns::class)->deliver($campaign);
        $this->assertSame(5, NotificationDelivery::query()->count());
        $this->app['auth']->forgetGuards();
        $this->asAdmin($admin)->patchJson("/api/v1/admin/campaigns/{$draft['uuid']}", ['title_en' => 'Changed'])->assertUnprocessable()
            ->assertJsonPath('code', 'campaign_not_editable');
        $this->assertTrue(AdminAuditLog::query()->where('action', 'notifications.campaign.sent')->where('reason', 'Downtime notice')->exists());
    }

    public function test_emergency_campaigns_ignore_opt_outs_and_drop_email(): void
    {
        $person = $this->withDevice($this->practiceOwner());
        NotificationPreference::query()->create(['user_id' => $person->id, 'category' => 'account_updates', 'channel' => 'push', 'enabled' => false]);
        $admin = $this->sender();
        $draft = $this->draft($admin, ['audience' => 'advocates', 'emergency' => true, 'channels' => ['in_app', 'push', 'email']]);
        $this->assertSame(['in_app', 'push'], $draft['channels']);
        $this->asAdmin($admin)->postJson("/api/v1/admin/campaigns/{$draft['uuid']}/send", ['reason' => 'Security incident'])->assertOk()
            ->assertJsonPath('data.report.channels.push.sent', 1);
    }

    public function test_selected_people_verified_filter_and_the_people_picker(): void
    {
        $verified = $this->practiceOwner(['name' => 'Asha Verified']);
        ($verified->advocateProfile ?? new AdvocateProfile)->forceFill(['user_id' => $verified->id, 'verification_status' => AdvocateVerificationStatus::Verified])->save();
        $this->practiceOwner(['name' => 'Ravi Unverified']);
        $client = $this->clientAccount(['name' => 'Asha Client', 'email' => 'asha.client@example.test']);
        $admin = $this->sender();

        $this->asAdmin($admin)->postJson('/api/v1/admin/campaigns/audience', ['audience' => 'advocates', 'filters' => ['verified_only' => true]])
            ->assertOk()->assertJsonPath('data.total', 1);
        $people = $this->asAdmin($admin)->getJson('/api/v1/admin/campaigns/people?search=Asha')->assertOk()->json('data.items');
        $this->assertCount(2, $people);
        $picked = collect($people)->firstWhere('uuid', $client->uuid);
        $this->assertSame(['client'], $picked['roles']);
        $this->assertStringNotContainsString('asha.client', (string) $picked['email']);

        $draft = $this->draft($admin, ['audience' => 'selected', 'users' => [$verified->uuid, $client->uuid]]);
        $this->assertSame(['advocates' => 1, 'clients' => 1, 'total' => 2], $draft['audience_counts']);
        $this->assertCount(2, $draft['selected']);
        $this->asAdmin($admin)->postJson("/api/v1/admin/campaigns/{$draft['uuid']}/send", ['reason' => 'Pilot users'])->assertOk()
            ->assertJsonPath('data.recipients_count', 2);

        $empty = $this->draft($admin, ['audience' => 'selected', 'users' => []]);
        $this->asAdmin($admin)->postJson("/api/v1/admin/campaigns/{$empty['uuid']}/send", ['reason' => 'Nobody'])->assertUnprocessable()
            ->assertJsonPath('code', 'no_recipients');
    }

    public function test_scheduled_campaigns_go_out_from_the_scheduler_and_can_be_cancelled(): void
    {
        $this->practiceOwner();
        $admin = $this->sender();
        $a = $this->draft($admin);
        $b = $this->draft($admin);
        $this->asAdmin($admin)->postJson("/api/v1/admin/campaigns/{$a['uuid']}/send", ['reason' => 'Later', 'scheduled_at' => now()->subMinute()->toIso8601String()])
            ->assertUnprocessable()->assertJsonValidationErrors('scheduled_at');
        $at = now()->addHour();
        $this->asAdmin($admin)->postJson("/api/v1/admin/campaigns/{$a['uuid']}/send", ['reason' => 'Later', 'scheduled_at' => $at->toIso8601String()])
            ->assertOk()->assertJsonPath('data.status', 'scheduled');
        $this->asAdmin($admin)->postJson("/api/v1/admin/campaigns/{$b['uuid']}/send", ['reason' => 'Later', 'scheduled_at' => $at->toIso8601String()])->assertOk();
        $this->asAdmin($admin)->postJson("/api/v1/admin/campaigns/{$b['uuid']}/cancel", ['reason' => 'Wrong date'])->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->artisan('legalworkspace:send-campaigns')->assertSuccessful();
        $this->assertSame('scheduled', NotificationCampaign::query()->where('uuid', $a['uuid'])->value('status')->value);

        Carbon::setTestNow($at->copy()->addMinute());
        $this->artisan('legalworkspace:send-campaigns')->assertSuccessful();
        $this->assertSame('sent', NotificationCampaign::query()->where('uuid', $a['uuid'])->value('status')->value);
        $this->assertSame('cancelled', NotificationCampaign::query()->where('uuid', $b['uuid'])->value('status')->value);
        Carbon::setTestNow();
    }

    public function test_templates_and_permissions(): void
    {
        $admin = $this->sender();
        $template = $this->asAdmin($admin)->postJson('/api/v1/admin/notification-templates', [
            'name' => 'Holiday', 'title_en' => 'Office closed', 'body_en' => 'Support is closed for the holiday.',
        ])->assertCreated()->json('data');
        $draft = $this->asAdmin($admin)->postJson('/api/v1/admin/campaigns', ['template' => $template['uuid'], 'audience' => 'clients'])
            ->assertCreated()->assertJsonPath('data.title_en', 'Office closed')->assertJsonPath('data.template.uuid', $template['uuid'])->json('data');
        $this->asAdmin($admin)->postJson("/api/v1/admin/notification-templates/{$template['uuid']}/archive")->assertOk()->assertJsonPath('data.archived', true);
        $this->asAdmin($admin)->getJson('/api/v1/admin/notification-templates')->assertJsonCount(0, 'data.items');
        $this->asAdmin($admin)->getJson("/api/v1/admin/campaigns/{$draft['uuid']}")->assertJsonPath('data.body_en', 'Support is closed for the holiday.');

        $this->app['auth']->forgetGuards();
        $writer = $this->adminWith(['notifications.view', 'notifications.create']);
        $this->asAdmin($writer)->postJson("/api/v1/admin/campaigns/{$draft['uuid']}/send", ['reason' => 'Try'])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($this->practiceOwner()))->getJson('/api/v1/admin/campaigns')->assertForbidden();
    }
}
