<?php

namespace Tests\Feature\Dashboard;

use App\Enums\DashboardModule;
use App\Enums\PlatformRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AuthTestHelpers;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use AuthTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    private function bearer(User $user): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$user->createToken('test', ['*'], now()->addDay())->plainTextToken];
    }

    /** Registers through the API so the practice, profile and welcome notice are real. */
    private function registerAdvocate(array $extra = []): array
    {
        $password = $this->strongPassword();
        $response = $this->postJson('/api/v1/auth/register/email', [
            'name' => 'Asha Verma', 'email' => 'asha@example.test', 'role' => 'advocate',
            'password' => $password, 'password_confirmation' => $password, 'device_name' => 'Test phone',
            ...$extra,
        ])->assertCreated();
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$response->json('data.token')];
    }

    public function test_dashboards_require_authentication(): void
    {
        $this->getJson('/api/v1/dashboard/advocate')->assertUnauthorized();
        $this->getJson('/api/v1/dashboard/client')->assertUnauthorized();
    }

    public function test_each_dashboard_is_limited_to_its_role(): void
    {
        $advocate = $this->bearer($this->makeUser(PlatformRole::Advocate));
        $this->withHeaders($advocate)->getJson('/api/v1/dashboard/client')->assertForbidden();

        $client = $this->bearer($this->makeUser(PlatformRole::Client));
        $this->withHeaders($client)->getJson('/api/v1/dashboard/advocate')->assertForbidden();

        $admin = $this->bearer($this->makeUser(PlatformRole::SuperAdmin));
        $this->withHeaders($admin)->getJson('/api/v1/dashboard/advocate')->assertForbidden();
        $this->withHeaders($admin)->getJson('/api/v1/dashboard/client')->assertForbidden();
    }

    public function test_suspended_users_cannot_open_a_dashboard(): void
    {
        $headers = $this->registerAdvocate();
        User::where('email', 'asha@example.test')->update(['status' => 'suspended']);

        $this->withHeaders($headers)->getJson('/api/v1/dashboard/advocate')->assertForbidden();
    }

    public function test_advocate_dashboard_uses_real_practice_profile_and_notifications(): void
    {
        $headers = $this->registerAdvocate(['enrollment_number' => 'D/1234/2020']);

        $response = $this->withHeaders($headers)->getJson('/api/v1/dashboard/advocate')->assertOk();

        $response
            ->assertJsonPath('data.user.name', 'Asha Verma')
            ->assertJsonPath('data.practice.name', 'Asha Verma')
            ->assertJsonPath('data.practice.type', 'individual_practice')
            ->assertJsonPath('data.practice.role', 'owner')
            ->assertJsonPath('data.verification_status', 'unverified')
            // Email + password + enrolment number are set; bar council is not.
            ->assertJsonPath('data.widgets.account_setup.status', 'ready')
            ->assertJsonPath('data.widgets.account_setup.data.completed', 3)
            ->assertJsonPath('data.widgets.account_setup.data.total', 4)
            ->assertJsonPath('data.widgets.account_setup.data.items.3', ['key' => 'bar_council', 'done' => false])
            // The welcome notice from registration (no new-device notice for the registration sign-in).
            ->assertJsonPath('data.widgets.notifications.status', 'ready')
            ->assertJsonPath('data.widgets.notifications.data.unread_count', 1)
            ->assertJsonPath('data.widgets.notifications.data.items.0.kind', 'account.welcome_advocate')
            ->assertJsonPath('data.widgets.notifications.data.items.0.read', false);

        $this->assertArrayNotHasKey('id', $response->json('data.practice'));
    }

    public function test_advocate_widgets_for_modules_that_are_switched_off_carry_no_data(): void
    {
        $headers = $this->registerAdvocate();
        // Client fees exist since Phase 13: real (zero) figures, never invented ones.
        $widgets = $this->withHeaders($headers)->getJson('/api/v1/dashboard/advocate')->assertOk()->json('data.widgets');
        $this->assertSame('ready', $widgets['fees']['status']);
        $this->assertSame(0, $widgets['fees']['data']['outstanding_minor']);

        config(['legalworkspace.features.billing' => false]);
        $widgets = $this->withHeaders($headers)->getJson('/api/v1/dashboard/advocate')->assertOk()->json('data.widgets');
        $expected = [
            'fees' => DashboardModule::Billing,
        ];
        foreach ($expected as $widget => $module) {
            $this->assertSame(['status' => 'unavailable', 'module' => $module->value, 'data' => null], $widgets[$widget], $widget);
        }
    }

    public function test_new_practice_shows_real_empty_case_hearing_and_client_widgets(): void
    {
        $headers = $this->registerAdvocate();
        $widgets = $this->withHeaders($headers)->getJson('/api/v1/dashboard/advocate')->assertOk()->json('data.widgets');

        $this->assertSame(['status' => 'ready', 'module' => null, 'data' => ['total' => 0, 'active' => 0, 'pending' => 0, 'closed' => 0, 'recent' => []]], $widgets['cases']);
        $this->assertSame(['status' => 'ready', 'module' => null, 'data' => ['today' => 0, 'this_week' => 0, 'overdue' => 0, 'items' => []]], $widgets['hearings']);
        $this->assertSame(['status' => 'ready', 'module' => null, 'data' => ['total' => 0, 'with_portal' => 0, 'recent' => []]], $widgets['clients']);
        $this->assertSame(['status' => 'ready', 'module' => null, 'data' => ['total' => 0, 'this_week' => 0, 'shared' => 0, 'recent' => []]], $widgets['documents']);
        $this->assertSame(['status' => 'ready', 'module' => null, 'data' => ['open' => 0, 'due_today' => 0, 'overdue' => 0, 'urgent' => 0, 'items' => []]], $widgets['tasks']);
        // Phase 09: Legal AI is real data; no provider is set up in tests.
        $this->assertSame(['status' => 'ready', 'module' => null, 'data' => [
            'available' => false, 'reason' => 'not_configured', 'conversations' => 0, 'requests_today' => 0, 'daily_request_limit' => 50, 'recent' => [],
        ]], $widgets['legal_ai']);
    }

    public function test_advocate_quick_actions_mark_unbuilt_modules_unavailable(): void
    {
        $headers = $this->registerAdvocate();
        $actions = collect($this->withHeaders($headers)->getJson('/api/v1/dashboard/advocate')->json('data.quick_actions'))->keyBy('key');

        foreach (['edit_profile', 'new_case', 'add_client', 'upload_document', 'schedule_hearing', 'add_task', 'ask_legal_ai', 'new_message'] as $key) {
            $this->assertTrue($actions[$key]['available'], $key);
            $this->assertNull($actions[$key]['module'], $key);
        }

        // Phase 09: with the AI assistant turned off the shortcut is unavailable again.
        config(['legalworkspace.features.ai_assistant' => false]);
        $actions = collect($this->withHeaders($headers)->getJson('/api/v1/dashboard/advocate')->json('data.quick_actions'))->keyBy('key');
        $this->assertSame(['key' => 'ask_legal_ai', 'available' => false, 'module' => 'legal_ai', 'reason' => 'feature_off'], $actions['ask_legal_ai']);
        $this->assertSame(['status' => 'unavailable', 'module' => 'legal_ai', 'data' => null],
            $this->withHeaders($headers)->getJson('/api/v1/dashboard/advocate')->json('data.widgets.legal_ai'));
    }

    public function test_new_message_quick_action_follows_the_messaging_feature(): void
    {
        $headers = $this->registerAdvocate();
        config(['legalworkspace.features.messaging' => false]);
        $actions = collect($this->withHeaders($headers)->getJson('/api/v1/dashboard/advocate')->json('data.quick_actions'))->keyBy('key');
        $this->assertSame(['key' => 'new_message', 'available' => false, 'module' => 'messaging', 'reason' => 'feature_off'], $actions['new_message']);
    }

    public function test_advocate_without_a_practice_gets_a_null_practice(): void
    {
        // An advocate created outside registration (no organization yet).
        $headers = $this->bearer($this->makeUser(PlatformRole::Advocate, ['email' => null, 'password' => null]));

        $this->withHeaders($headers)->getJson('/api/v1/dashboard/advocate')->assertOk()
            ->assertJsonPath('data.practice', null)
            ->assertJsonPath('data.verification_status', 'unverified')
            ->assertJsonPath('data.widgets.account_setup.data.completed', 0)
            ->assertJsonPath('data.widgets.notifications.data.unread_count', 0)
            ->assertJsonPath('data.widgets.notifications.data.items', [])
            // No practice → nothing to count, and no case or client can be created yet.
            ->assertJsonPath('data.widgets.cases.status', 'unavailable')
            ->assertJsonPath('data.widgets.clients.status', 'unavailable')
            ->assertJsonPath('data.quick_actions.1.available', false);
    }

    public function test_client_dashboard_reports_real_setup_empty_cases_and_unavailable_modules(): void
    {
        $user = $this->makeUser(PlatformRole::Client, ['email' => 'client@example.test', 'password' => null]);
        $widgets = $this->withHeaders($this->bearer($user))->getJson('/api/v1/dashboard/client')->assertOk()
            ->assertJsonPath('data.user.name', $user->name)
            ->assertJsonMissingPath('data.practice')
            ->json('data.widgets');

        $this->assertSame(['completed' => 1, 'total' => 2], array_intersect_key($widgets['account_setup']['data'], ['completed' => 1, 'total' => 1]));
        // Fees are real since Phase 13: nothing billed yet.
        $this->assertSame('ready', $widgets['payments']['status']);
        $this->assertSame(0, $widgets['payments']['data']['balance_minor']);
        $this->assertSame(0, $widgets['payments']['data']['billed_minor']);
        // Documents are real since Phase 06: nothing shared yet.
        $this->assertSame(['status' => 'ready', 'module' => null, 'data' => ['total' => 0, 'recent' => []]], $widgets['documents']);
        // Not linked to any advocate yet: real, empty case data.
        $this->assertSame(['linked' => false, 'total' => 0, 'items' => []], $widgets['cases']['data']);
        $this->assertSame(['case' => null], $widgets['next_hearing']['data']);
        $this->assertSame(['active' => 0, 'pending' => 0, 'closed' => 0], $widgets['case_status']['data']);
        $this->assertSame(['items' => []], $widgets['advocate']['data']);
        $this->assertSame('ready', $widgets['notifications']['status']);
    }

    public function test_notification_text_follows_the_request_language(): void
    {
        $headers = $this->registerAdvocate();

        $title = $this->withHeaders([...$headers, 'Accept-Language' => 'hi'])
            ->getJson('/api/v1/dashboard/advocate')->json('data.widgets.notifications.data.items.0.title');

        $this->assertSame(trans('notifications.account.welcome_advocate.title', [], 'hi'), $title);
        $this->assertNotSame(trans('notifications.account.welcome_advocate.title', [], 'en'), $title);
    }
}
