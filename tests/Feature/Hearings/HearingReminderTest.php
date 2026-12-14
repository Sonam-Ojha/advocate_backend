<?php

namespace Tests\Feature\Hearings;

use App\Enums\MembershipRole;
use App\Jobs\SendHearingReminder;
use App\Models\Hearing;
use App\Models\HearingReminder;
use App\Models\NotificationDelivery;
use App\Models\PushToken;
use App\Services\Reminders\HearingReminders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AuthTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

class HearingReminderTest extends TestCase
{
    use AuthTestHelpers, HearingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->freezeNow(); // 8 Dec 2026, 10:00 IST
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<int, array{0: string, 1: int, 2: string, 3: string}> audience, days, remind_at (IST), status */
    private function plan(string $hearingUuid): array
    {
        return HearingReminder::query()
            ->where('hearing_id', Hearing::query()->where('uuid', $hearingUuid)->value('id'))
            ->orderBy('remind_at')->orderBy('audience')
            ->get()
            ->map(fn (HearingReminder $r) => [$r->audience->value, $r->days_before, $r->remind_at->setTimezone('Asia/Kolkata')->format('Y-m-d H:i'), $r->status->value])
            ->all();
    }

    private function runScheduler(): void
    {
        $this->artisan('legalworkspace:send-hearing-reminders')->assertSuccessful();
    }

    public function test_default_reminders_are_four_and_three_days_for_advocates_and_two_and_one_for_clients(): void
    {
        $advocate = $this->practiceOwner();
        [$client] = $this->portalClient($advocate);
        $case = $this->caseOf($advocate, [$client, $this->clientOf($advocate)]); // the second client has no portal account
        $uuid = $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-20', 'hearing_time' => '10:30']);

        $this->assertSame([
            ['advocate', 4, '2026-12-16 09:00', 'pending'],
            ['advocate', 3, '2026-12-17 09:00', 'pending'],
            ['client', 2, '2026-12-18 09:00', 'pending'],
            ['client', 1, '2026-12-19 09:00', 'pending'],
        ], $this->plan($uuid));
    }

    public function test_reminders_whose_time_has_passed_are_not_planned(): void
    {
        $advocate = $this->practiceOwner();
        [$client] = $this->portalClient($advocate);
        $case = $this->caseOf($advocate, [$client]);
        // Hearing on 10 Dec: 4/3/2-day reminders would have been due on 6, 7 and 8 Dec 09:00 (before now).
        $uuid = $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-10']);

        $this->assertSame([['client', 1, '2026-12-09 09:00', 'pending']], $this->plan($uuid));
    }

    public function test_changing_the_date_cancels_old_reminders_and_plans_new_ones(): void
    {
        $advocate = $this->practiceOwner();
        [$client] = $this->portalClient($advocate);
        $case = $this->caseOf($advocate, [$client]);
        $uuid = $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-20']);

        $this->withHeaders($this->bearer($advocate))->patchJson("/api/v1/hearings/{$uuid}", ['hearing_date' => '2026-12-28'])->assertOk();

        $plan = $this->plan($uuid);
        $this->assertSame(4, collect($plan)->where(3, 'cancelled')->count());
        $this->assertSame([
            ['advocate', 4, '2026-12-24 09:00', 'pending'],
            ['advocate', 3, '2026-12-25 09:00', 'pending'],
            ['client', 2, '2026-12-26 09:00', 'pending'],
            ['client', 1, '2026-12-27 09:00', 'pending'],
        ], collect($plan)->where(3, 'pending')->values()->all());

        // Moving back revives the original reminders instead of adding copies.
        $this->withHeaders($this->bearer($advocate))->patchJson("/api/v1/hearings/{$uuid}", ['hearing_date' => '2026-12-20'])->assertOk();
        $this->assertSame(8, HearingReminder::query()->count());
        $this->assertSame(['2026-12-16 09:00', '2026-12-17 09:00', '2026-12-18 09:00', '2026-12-19 09:00'], collect($this->plan($uuid))->where(3, 'pending')->pluck(2)->values()->all());
    }

    public function test_due_reminders_are_sent_once_on_the_users_channels(): void
    {
        $advocate = $this->practiceOwner(['email' => 'advocate@example.test']);
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)], ['title' => 'Mehta v. Mehta']);
        $uuid = $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-20', 'hearing_time' => '10:30', 'courtroom' => 'Court 4']);

        // Not due yet.
        $this->runScheduler();
        $this->assertSame(0, NotificationDelivery::query()->count());

        Carbon::setTestNow(Carbon::parse('2026-12-16 09:00:30', 'Asia/Kolkata')->utc());
        $this->runScheduler(); // queue is sync in tests: the job runs now

        $reminder = HearingReminder::query()->where('days_before', 4)->sole();
        $this->assertSame('sent', $reminder->status->value);
        $deliveries = NotificationDelivery::query()->orderBy('id')->get();
        $this->assertSame(['in_app', 'email'], $deliveries->pluck('channel')->map->value->all());
        $this->assertSame(['sent', 'logged'], $deliveries->pluck('status')->map->value->all());
        $this->assertSame('hearings.reminder', $deliveries[0]->kind);

        $notification = $advocate->notifications()->sole();
        $this->assertSame(['kind' => 'hearings.reminder', 'params' => [
            'case' => 'Mehta v. Mehta', 'date' => '20/12/2026', 'details' => '20/12/2026 · 10:30 · District Court · Court 4', 'days' => '4',
        ]], $notification->data);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/account/notifications')->assertOk()
            ->assertJsonPath('data.0.title', 'Hearing in 4 days: Mehta v. Mehta');

        // Running again (or a retried job) sends nothing more.
        $this->runScheduler();
        app(HearingReminders::class)->deliver($reminder->id);
        (new SendHearingReminder($reminder->id))->handle(app(HearingReminders::class));
        $this->assertSame(2, NotificationDelivery::query()->count());
        $this->assertSame(1, $advocate->notifications()->count());

        // History for the advocate (hearing view) and for the user.
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/hearings/{$uuid}/reminders")->assertOk()
            ->assertJsonPath('data.items.0.status', 'sent')
            ->assertJsonPath('data.items.0.deliveries.1.channel', 'email')
            ->assertJsonPath('data.items.1.status', 'pending');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/account/notification-deliveries')->assertOk()
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.items.0.title', 'Hearing in 4 days: Mehta v. Mehta');
    }

    public function test_a_sent_reminder_is_not_sent_again_when_the_date_moves_away_and_back(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)]);
        $uuid = $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-20']);

        Carbon::setTestNow(Carbon::parse('2026-12-16 09:05', 'Asia/Kolkata')->utc());
        $this->runScheduler();
        $this->assertSame(1, $advocate->notifications()->count());

        $headers = $this->bearer($advocate);
        $this->withHeaders($headers)->patchJson("/api/v1/hearings/{$uuid}", ['hearing_date' => '2026-12-27'])->assertOk();
        $this->withHeaders($headers)->patchJson("/api/v1/hearings/{$uuid}", ['hearing_date' => '2026-12-20'])->assertOk();
        $this->runScheduler();

        $this->assertSame(1, $advocate->notifications()->count());
        $this->assertSame('sent', HearingReminder::query()->where('days_before', 4)->whereDate('hearing_date', '2026-12-20')->sole()->status->value);
    }

    public function test_a_claimed_reminder_is_skipped_when_the_hearing_no_longer_needs_it(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)]);
        $uuid = $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-20']);

        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-16 09:01', 'Asia/Kolkata')->utc());
        $this->assertSame(1, app(HearingReminders::class)->dispatchDue());
        Queue::assertPushed(SendHearingReminder::class, 1);
        $this->assertSame(0, app(HearingReminders::class)->dispatchDue()); // already claimed

        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/hearings/{$uuid}/outcome", ['status' => 'cancelled'])->assertOk();
        $reminder = HearingReminder::query()->where('status', 'queued')->sole();
        app(HearingReminders::class)->deliver($reminder->id);

        $this->assertSame(['skipped', 'hearing_cancelled'], [$reminder->fresh()->status->value, $reminder->fresh()->skip_reason]);
        $this->assertSame(0, $advocate->notifications()->count());
        $this->assertSame(0, HearingReminder::query()->where('status', 'pending')->count()); // the 3-day one was cancelled
    }

    public function test_closing_or_archiving_the_case_cancels_pending_reminders_and_restoring_replans(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)]);
        $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-20']);
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson("/api/v1/cases/{$case->uuid}/archive")->assertOk();
        $this->assertSame(0, HearingReminder::query()->where('status', 'pending')->count());
        $this->withHeaders($headers)->postJson("/api/v1/cases/{$case->uuid}/restore")->assertOk();
        $this->assertSame(2, HearingReminder::query()->where('status', 'pending')->count());
        $this->withHeaders($headers)->patchJson("/api/v1/cases/{$case->uuid}", ['status' => 'closed'])->assertOk();
        $this->assertSame(0, HearingReminder::query()->where('status', 'pending')->count());
    }

    public function test_clients_get_reminders_once_linked_and_hearing_updates_in_app(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate);
        $case = $this->caseOf($advocate, [$client], ['title' => 'Gupta v. Gupta']);
        $uuid = $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-20']);
        $this->assertSame(0, HearingReminder::query()->where('audience', 'client')->count());

        [, $user] = $this->portalClient($advocate);
        $client->forceFill(['user_id' => $user->id])->save();
        app(HearingReminders::class)->planClient($client);
        $this->assertSame(2, HearingReminder::query()->where('audience', 'client')->where('user_id', $user->id)->count());

        $this->withHeaders($this->bearer($advocate))->patchJson("/api/v1/hearings/{$uuid}", ['hearing_date' => '2026-12-22'])->assertOk();
        $this->assertSame(['kind' => 'hearings.rescheduled', 'params' => [
            'case' => 'Gupta v. Gupta', 'date' => '22/12/2026', 'details' => '22/12/2026 · District Court', 'from' => '20/12/2026',
        ]], $user->notifications()->sole()->data);
    }

    public function test_practice_reminder_settings_change_timings_and_replan(): void
    {
        $owner = $this->practiceOwner();
        $member = $this->practiceMember($owner, MembershipRole::Advocate);
        [$client] = $this->portalClient($owner);
        $case = $this->caseOf($owner, [$client]);
        $uuid = $this->scheduleOn($owner, $case, ['hearing_date' => '2026-12-20']);

        $this->withHeaders($this->bearer($member))->getJson('/api/v1/reminder-settings')->assertOk()
            ->assertJsonPath('data.settings.advocate_days', [4, 3])
            ->assertJsonPath('data.settings.client_days', [2, 1])
            ->assertJsonPath('data.settings.send_time', '09:00')
            ->assertJsonPath('data.settings.timezone', 'Asia/Kolkata')
            ->assertJsonPath('data.can_edit', false);
        $this->withHeaders($this->bearer($member))->putJson('/api/v1/reminder-settings', [
            'advocate_days' => [1], 'client_days' => [], 'send_time' => '08:00', 'client_reminders' => true,
        ])->assertForbidden();

        $headers = $this->bearer($owner);
        $this->withHeaders($headers)->putJson('/api/v1/reminder-settings', [
            'advocate_days' => [7, 7, 0], 'client_days' => [31], 'send_time' => '8am', 'client_reminders' => 'maybe',
        ])->assertUnprocessable()->assertJsonValidationErrors(['advocate_days.0', 'advocate_days.2', 'client_days.0', 'send_time', 'client_reminders']);

        $this->withHeaders($headers)->putJson('/api/v1/reminder-settings', [
            'advocate_days' => [5, 2], 'client_days' => [1], 'send_time' => '18:30', 'client_reminders' => true,
        ])->assertOk()->assertJsonPath('data.settings.advocate_days', [5, 2])->assertJsonPath('data.settings.customized', true);

        $this->assertSame([
            ['advocate', 5, '2026-12-15 18:30', 'pending'],
            ['advocate', 2, '2026-12-18 18:30', 'pending'],
            ['client', 1, '2026-12-19 18:30', 'pending'],
        ], collect($this->plan($uuid))->where(3, 'pending')->values()->all());

        // Clients switched off.
        $this->withHeaders($headers)->putJson('/api/v1/reminder-settings', [
            'advocate_days' => [5, 2], 'client_days' => [1], 'send_time' => '18:30', 'client_reminders' => false,
        ])->assertOk();
        $this->assertSame(0, HearingReminder::query()->where('audience', 'client')->where('status', 'pending')->count());

        // Back to the defaults.
        $this->withHeaders($headers)->deleteJson('/api/v1/reminder-settings')->assertOk()->assertJsonPath('data.settings.customized', false);
        $this->assertSame(4, HearingReminder::query()->where('status', 'pending')->count());
    }

    public function test_preferences_choose_channels_and_unknown_providers_are_recorded_as_failed(): void
    {
        config([
            'legalworkspace.notifications.channels.sms' => ['enabled' => true, 'provider' => 'no-such-gateway'],
            'legalworkspace.notifications.channels.whatsapp' => ['enabled' => true, 'provider' => 'log'],
            'legalworkspace.notifications.defaults.sms' => true,
            'legalworkspace.notifications.defaults.whatsapp' => true,
        ]);
        $advocate = $this->practiceOwner(['phone' => '+919876543210']);
        $this->withHeaders($this->bearer($advocate))->putJson('/api/v1/account/notification-preferences', [
            'categories' => ['hearing_reminders' => ['email' => false, 'in_app' => false]],
        ])->assertOk();
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)]);
        $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-20']);

        Carbon::setTestNow(Carbon::parse('2026-12-16 09:00', 'Asia/Kolkata')->utc());
        $this->runScheduler();

        $deliveries = NotificationDelivery::query()->orderBy('id')->get()->mapWithKeys(fn ($d) => [$d->channel->value => [$d->status->value, $d->error_code]]);
        $this->assertSame([
            'in_app' => ['sent', null], // cannot be switched off
            'sms' => ['failed', 'unknown_provider'],
            'whatsapp' => ['logged', null],
        ], $deliveries->all());
        $this->assertSame('sent', HearingReminder::query()->where('days_before', 4)->sole()->status->value);
    }

    public function test_expo_push_sends_to_registered_devices_and_forgets_dead_tokens(): void
    {
        config(['legalworkspace.notifications.channels.push' => ['enabled' => true, 'provider' => 'expo', 'expo_access_token' => null]]);
        Http::fake(['exp.host/*' => Http::response(['data' => [
            ['status' => 'ok', 'id' => 'ticket-1'],
            ['status' => 'error', 'details' => ['error' => 'DeviceNotRegistered']],
        ]])]);
        $advocate = $this->practiceOwner();
        $headers = $this->bearer($advocate);
        $this->withHeaders($headers)->postJson('/api/v1/account/push-tokens', ['token' => 'ExponentPushToken[aaaaaaaaaaaa]', 'platform' => 'android'])->assertCreated();
        $this->withHeaders($headers)->postJson('/api/v1/account/push-tokens', ['token' => 'ExponentPushToken[bbbbbbbbbbbb]', 'platform' => 'ios'])->assertCreated();
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)], ['title' => 'Rao v. Rao']);
        $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-20']);

        Carbon::setTestNow(Carbon::parse('2026-12-16 09:00', 'Asia/Kolkata')->utc());
        $this->runScheduler();

        $push = NotificationDelivery::query()->where('channel', 'push')->sole();
        $this->assertSame(['sent', 'expo', 'ticket-1'], [$push->status->value, $push->provider, $push->provider_message_id]);
        $this->assertSame(['ExponentPushToken[aaaaaaaaaaaa]'], PushToken::query()->pluck('token')->all());
        Http::assertSent(fn ($request) => $request->url() === 'https://exp.host/--/api/v2/push/send'
            && $request[0]['title'] === 'Hearing in 4 days: Rao v. Rao'
            && $request[0]['data']['case'] === $case->uuid);
    }

    public function test_log_adapters_refuse_to_pretend_in_production(): void
    {
        config(['legalworkspace.notifications.channels.whatsapp' => ['enabled' => true, 'provider' => 'log'], 'legalworkspace.notifications.defaults.whatsapp' => true]);
        $advocate = $this->practiceOwner(['phone' => '+919876543210']);
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)]);
        $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-20']);

        $this->app['env'] = 'production';
        Carbon::setTestNow(Carbon::parse('2026-12-16 09:00', 'Asia/Kolkata')->utc());
        app(HearingReminders::class)->dispatchDue();
        $this->app['env'] = 'testing';

        $this->assertSame(['failed', 'log_driver_in_production'], [
            NotificationDelivery::query()->where('channel', 'whatsapp')->sole()->status->value,
            NotificationDelivery::query()->where('channel', 'whatsapp')->sole()->error_code,
        ]);
    }

    public function test_plan_command_plans_reminders_for_hearings_copied_from_cases(): void
    {
        $advocate = $this->practiceOwner();
        // caseOf() writes the hearing row directly, like the Phase 07 migration does.
        $this->caseOf($advocate, [$this->clientOf($advocate)], ['next_hearing_date' => '2026-12-20']);
        $this->assertSame(0, HearingReminder::query()->count());

        $this->artisan('legalworkspace:plan-hearing-reminders')->expectsOutputToContain('1 hearing')->assertSuccessful();
        $this->assertSame(2, HearingReminder::query()->where('status', 'pending')->count());
        $this->artisan('legalworkspace:plan-hearing-reminders')->assertSuccessful();
        $this->assertSame(2, HearingReminder::query()->count());
    }

    public function test_scheduler_runs_the_reminder_command_every_minute(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('legalworkspace:send-hearing-reminders')->assertSuccessful();
    }
}
