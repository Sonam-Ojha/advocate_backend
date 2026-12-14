<?php

namespace Tests\Feature\Preferences;

use App\Enums\MembershipRole;
use App\Enums\PlatformRole;
use App\Models\UserPreference;
use App\Services\Preferences\DashboardWidgets;
use App\Services\Preferences\QuickActions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\ChamberTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 15 (D2–D4): theme, text size, dashboard layout and quick actions stored on the server,
 * validated against the registries, with availability decided by permissions, the subscription
 * and feature switches.
 */
class PreferencesTest extends TestCase
{
    use AuthTestHelpers, BillingTestHelpers, ChamberTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    /** @return array<string, array<string, mixed>> */
    private function widgets(array $headers): array
    {
        $this->app['auth']->forgetGuards();

        return collect($this->withHeaders($headers)->getJson('/api/v1/account/preferences')->assertOk()->json('data.dashboard.widgets'))
            ->keyBy('key')->all();
    }

    /** @return array<string, array<string, mixed>> */
    private function actions(array $headers): array
    {
        $this->app['auth']->forgetGuards();

        return collect($this->withHeaders($headers)->getJson('/api/v1/account/preferences')->assertOk()->json('data.quick_actions.catalogue'))
            ->keyBy('key')->all();
    }

    public function test_preferences_need_authentication(): void
    {
        $this->getJson('/api/v1/account/preferences')->assertUnauthorized();
        $this->patchJson('/api/v1/account/preferences', ['theme' => 'dark'])->assertUnauthorized();
        $this->postJson('/api/v1/account/preferences/reset', ['section' => 'all'])->assertUnauthorized();
        $this->patchJson('/api/v1/account/onboarding', ['action' => 'dismiss'])->assertUnauthorized();
    }

    public function test_an_advocate_gets_the_defaults_without_a_stored_row(): void
    {
        $owner = $this->practiceOwner();

        $data = $this->withHeaders($this->bearer($owner))->getJson('/api/v1/account/preferences')->assertOk()->json('data');

        $this->assertSame('system', $data['theme']);
        $this->assertSame('default', $data['font_size']);
        $this->assertTrue($data['dashboard']['is_default']);
        $this->assertSame(DashboardWidgets::ADVOCATE, array_column($data['dashboard']['widgets'], 'key'));
        foreach ($data['dashboard']['widgets'] as $widget) {
            $this->assertSame(['key', 'visible', 'available', 'module', 'reason'], array_keys($widget));
            $this->assertTrue($widget['visible']);
            $this->assertTrue($widget['available'], $widget['key']);
        }
        $this->assertTrue($data['quick_actions']['is_default']);
        $this->assertSame(QuickActions::DEFAULT_SELECTION, $data['quick_actions']['selected']);
        $this->assertSame(QuickActions::CATALOGUE, array_column($data['quick_actions']['catalogue'], 'key'));
        $this->assertSame(['key' => 'record_income', 'available' => true, 'module' => null, 'reason' => null],
            collect($data['quick_actions']['catalogue'])->firstWhere('key', 'record_income'));
        $this->assertSame('advocate', $data['onboarding']['role']);
        $this->assertNull($data['onboarding']['dismissed_at']);
        $this->assertSame(0, UserPreference::query()->count(), 'reading never creates a row');
    }

    public function test_changes_are_saved_and_shared_between_the_website_and_the_app(): void
    {
        $owner = $this->practiceOwner();
        $web = $this->bearer($owner);
        $phone = $this->bearer($owner);

        $this->withHeaders($web)->patchJson('/api/v1/account/preferences', [
            'theme' => 'dark',
            'font_size' => 'xlarge',
            'dashboard' => ['widgets' => [
                ['key' => 'pending_tasks', 'visible' => true],
                ['key' => 'today_hearings', 'visible' => false],
            ]],
            'quick_actions' => ['selected' => ['record_income', 'new_case', 'ask_legal_ai']],
        ])->assertOk()
            ->assertJsonPath('message', __('preferences.saved'))
            ->assertJsonPath('data.theme', 'dark')
            ->assertJsonPath('data.font_size', 'xlarge')
            ->assertJsonPath('data.dashboard.is_default', false)
            ->assertJsonPath('data.quick_actions.selected', ['record_income', 'new_case', 'ask_legal_ai']);

        $this->app['auth']->forgetGuards();
        $data = $this->withHeaders($phone)->getJson('/api/v1/account/preferences')->assertOk()->json('data');
        $keys = array_column($data['dashboard']['widgets'], 'key');
        // The two widgets the advocate placed come first; every other widget is appended, visible.
        $this->assertSame(['pending_tasks', 'today_hearings'], array_slice($keys, 0, 2));
        $this->assertFalse($data['dashboard']['widgets'][1]['visible']);
        $this->assertCount(count(DashboardWidgets::ADVOCATE), $keys);
        $this->assertTrue($data['dashboard']['widgets'][2]['visible']);

        // auth/me carries theme and text size for start-up.
        $this->app['auth']->forgetGuards();
        $this->withHeaders($phone)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.preferences', ['theme' => 'dark', 'font_size' => 'xlarge']);

        // The advocate dashboard follows the selection and its order.
        $this->app['auth']->forgetGuards();
        $actions = $this->withHeaders($phone)->getJson('/api/v1/dashboard/advocate')->assertOk()->json('data.quick_actions');
        $this->assertSame(['record_income', 'new_case', 'ask_legal_ai'], array_column($actions, 'key'));
        $this->assertSame(1, UserPreference::query()->count());
    }

    public function test_auth_me_reports_default_preferences(): void
    {
        $client = $this->makeUser(PlatformRole::Client);

        $this->withHeaders($this->bearer($client))->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.preferences', ['theme' => 'system', 'font_size' => 'default']);
    }

    public function test_unknown_or_repeated_keys_and_bad_values_are_refused_with_translated_messages(): void
    {
        $headers = $this->bearer($this->practiceOwner());

        $this->withHeaders($headers)->patchJson('/api/v1/account/preferences', ['theme' => 'neon'])
            ->assertUnprocessable()->assertJsonValidationErrors(['theme' => __('preferences.errors.theme')]);
        $this->withHeaders($headers)->patchJson('/api/v1/account/preferences', ['font_size' => 'huge'])
            ->assertUnprocessable()->assertJsonValidationErrors(['font_size']);
        $this->withHeaders($headers)->patchJson('/api/v1/account/preferences', ['dashboard' => ['widgets' => [['key' => 'weather', 'visible' => true]]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['dashboard.widgets.0.key' => __('preferences.errors.unknown_widget')]);
        $this->withHeaders($headers)->patchJson('/api/v1/account/preferences', ['dashboard' => ['widgets' => [
            ['key' => 'notifications', 'visible' => true], ['key' => 'notifications', 'visible' => false],
        ]]])->assertUnprocessable()->assertJsonValidationErrors(['dashboard.widgets.0.key']);
        $this->withHeaders($headers)->patchJson('/api/v1/account/preferences', ['dashboard' => ['widgets' => [['key' => 'notifications']]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['dashboard.widgets.0.visible']);
        $this->withHeaders($headers)->patchJson('/api/v1/account/preferences', ['quick_actions' => ['selected' => ['launch_rocket']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['quick_actions.selected.0' => __('preferences.errors.unknown_action')]);
        $this->withHeaders($headers)->patchJson('/api/v1/account/preferences', ['quick_actions' => ['selected' => ['new_case', 'new_case']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['quick_actions.selected.0']);
        $this->withHeaders($headers)->patchJson('/api/v1/account/preferences', ['quick_actions' => ['order' => ['new_case']]])
            ->assertUnprocessable();

        // Hindi messages for a Hindi reader.
        $this->withHeaders($headers + ['Accept-Language' => 'hi'])
            ->patchJson('/api/v1/account/preferences', ['dashboard' => ['widgets' => [['key' => 'weather', 'visible' => true]]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['dashboard.widgets.0.key' => __('preferences.errors.unknown_widget', [], 'hi')]);

        $this->assertSame(0, UserPreference::query()->count());
    }

    public function test_a_client_has_client_widgets_and_no_quick_actions(): void
    {
        $headers = $this->bearer($this->makeUser(PlatformRole::Client));

        $data = $this->withHeaders($headers)->getJson('/api/v1/account/preferences')->assertOk()->json('data');
        $this->assertSame(DashboardWidgets::CLIENT, array_column($data['dashboard']['widgets'], 'key'));
        $this->assertSame([], $data['quick_actions']['selected']);
        $this->assertSame([], $data['quick_actions']['catalogue']);
        $this->assertSame('client', $data['onboarding']['role']);

        // Advocate widgets and actions do not exist for a client.
        $this->withHeaders($headers)->patchJson('/api/v1/account/preferences', ['dashboard' => ['widgets' => [['key' => 'active_cases', 'visible' => true]]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['dashboard.widgets.0.key']);
        $this->withHeaders($headers)->patchJson('/api/v1/account/preferences', ['quick_actions' => ['selected' => ['new_case']]])
            ->assertUnprocessable();
        $this->withHeaders($headers)->patchJson('/api/v1/account/preferences', [
            'theme' => 'light', 'dashboard' => ['widgets' => [['key' => 'my_fees', 'visible' => false]]],
        ])->assertOk()->assertJsonPath('data.theme', 'light')->assertJsonPath('data.dashboard.widgets.0.key', 'my_fees');
    }

    public function test_the_super_admin_has_display_preferences_only(): void
    {
        $headers = $this->bearer($this->superAdmin());

        $this->withHeaders($headers)->patchJson('/api/v1/account/preferences', ['theme' => 'dark'])->assertOk()
            ->assertJsonPath('data.theme', 'dark')
            ->assertJsonPath('data.dashboard.widgets', [])
            ->assertJsonPath('data.quick_actions.catalogue', [])
            ->assertJsonPath('data.onboarding.role', 'admin')
            ->assertJsonPath('data.onboarding.steps', []);
    }

    public function test_unknown_stored_keys_are_dropped_and_new_widgets_appended(): void
    {
        $owner = $this->practiceOwner();
        UserPreference::query()->create(['user_id' => $owner->id, 'dashboard' => ['widgets' => [
            ['key' => 'retired_widget', 'visible' => true], ['key' => 'chambers', 'visible' => false],
        ]], 'quick_actions' => ['selected' => ['retired_action', 'add_task']]]);

        $data = $this->withHeaders($this->bearer($owner))->getJson('/api/v1/account/preferences')->assertOk()->json('data');
        $this->assertSame('chambers', $data['dashboard']['widgets'][0]['key']);
        $this->assertFalse($data['dashboard']['widgets'][0]['visible']);
        $this->assertNotContains('retired_widget', array_column($data['dashboard']['widgets'], 'key'));
        $this->assertCount(count(DashboardWidgets::ADVOCATE), $data['dashboard']['widgets']);
        $this->assertSame(['add_task'], $data['quick_actions']['selected']);
    }

    public function test_reset_restores_each_section(): void
    {
        $owner = $this->practiceOwner();
        $headers = $this->bearer($owner);
        $this->withHeaders($headers)->patchJson('/api/v1/account/preferences', [
            'theme' => 'dark', 'font_size' => 'large',
            'dashboard' => ['widgets' => [['key' => 'chambers', 'visible' => false]]],
            'quick_actions' => ['selected' => ['add_task']],
        ])->assertOk();

        $this->withHeaders($headers)->postJson('/api/v1/account/preferences/reset', ['section' => 'dashboard'])->assertOk()
            ->assertJsonPath('message', __('preferences.reset'))
            ->assertJsonPath('data.dashboard.is_default', true)
            ->assertJsonPath('data.quick_actions.selected', ['add_task'])
            ->assertJsonPath('data.theme', 'dark');
        $this->withHeaders($headers)->postJson('/api/v1/account/preferences/reset', ['section' => 'quick_actions'])->assertOk()
            ->assertJsonPath('data.quick_actions.is_default', true)
            ->assertJsonPath('data.quick_actions.selected', QuickActions::DEFAULT_SELECTION);
        $this->withHeaders($headers)->postJson('/api/v1/account/preferences/reset', ['section' => 'all'])->assertOk()
            ->assertJsonPath('data.theme', 'system')
            ->assertJsonPath('data.font_size', 'default');
        $this->withHeaders($headers)->postJson('/api/v1/account/preferences/reset', ['section' => 'everything'])
            ->assertUnprocessable()->assertJsonValidationErrors(['section' => __('preferences.errors.section')]);
    }

    public function test_availability_follows_the_members_chamber_permissions(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $junior = $this->joinChamber($chamber, MembershipRole::JuniorAdvocate);
        $headers = $this->inPractice($junior, $chamber);

        $actions = $this->actions($headers);
        // Junior advocates hold hearings.manage and documents.upload, not cases.manage or finances.
        $this->assertSame(['key' => 'new_case', 'available' => false, 'module' => 'cases', 'reason' => 'permission'], $actions['new_case']);
        $this->assertSame('permission', $actions['add_client']['reason']);
        $this->assertSame('permission', $actions['add_case_note']['reason']);
        $this->assertSame(['key' => 'record_payment', 'available' => false, 'module' => 'billing', 'reason' => 'permission'], $actions['record_payment']);
        $this->assertTrue($actions['schedule_hearing']['available']);
        $this->assertTrue($actions['upload_document']['available']);
        $this->assertTrue($actions['add_task']['available']);
        $this->assertTrue($actions['create_reminder']['available']);

        $this->withHeaders($headers);
        $widgets = $this->widgets($headers);
        $this->assertSame(['available' => false, 'module' => 'billing', 'reason' => 'permission'],
            array_intersect_key($widgets['income_summary'], array_flip(['available', 'module', 'reason'])));
        $this->assertTrue($widgets['active_cases']['available']);

        // The same dashboard quick actions, in their own practice (owner there): everything is open.
        $own = $this->bearer($junior);
        $this->assertTrue($this->actions($own)['new_case']['available']);
        $this->assertTrue($this->widgets($own)['income_summary']['available']);
    }

    public function test_an_advocate_without_a_practice_cannot_create_practice_records(): void
    {
        $headers = $this->bearer($this->makeUser(PlatformRole::Advocate));

        $actions = $this->actions($headers);
        $this->assertSame(['key' => 'new_case', 'available' => false, 'module' => 'cases', 'reason' => 'no_practice'], $actions['new_case']);
        $this->assertSame('no_practice', $actions['add_task']['reason']);
        $this->assertTrue($actions['edit_profile']['available']);
        $this->assertTrue($actions['new_message']['available']);
        $this->assertSame('no_practice', $this->widgets($headers)['active_cases']['reason']);
    }

    public function test_read_only_subscription_and_missing_plan_features_are_reported(): void
    {
        $this->enforceSubscriptions(trial: false);
        $expired = $this->practiceOwner();
        $this->trial($expired, now()->subDay());
        $headers = $this->bearer($expired);

        $actions = $this->actions($headers);
        $this->assertSame(['key' => 'new_case', 'available' => false, 'module' => 'cases', 'reason' => 'subscription'], $actions['new_case']);
        $this->assertSame('subscription', $actions['new_message']['reason']);
        $this->assertTrue($actions['edit_profile']['available']);
        // Reading stays possible in read-only mode: the widgets are still available.
        $this->assertTrue($this->widgets($headers)['active_cases']['available']);
        $this->assertSame('subscription', $this->widgets($headers)['ai_shortcuts']['reason']);

        // A plan without the AI assistant and finance.
        $basic = $this->practiceOwner();
        $this->subscribe($basic, $this->billingPlan(['features' => ['chambers']]));
        $headers = $this->bearer($basic);
        $actions = $this->actions($headers);
        $this->assertTrue($actions['new_case']['available']);
        $this->assertSame(['key' => 'ask_legal_ai', 'available' => false, 'module' => 'legal_ai', 'reason' => 'subscription'], $actions['ask_legal_ai']);
        $this->assertSame('subscription', $actions['record_expense']['reason']);
        $this->assertSame('subscription', $this->widgets($headers)['ai_shortcuts']['reason']);
        // Finance figures are a read: the widget stays available.
        $this->assertTrue($this->widgets($headers)['income_summary']['available']);
    }

    public function test_feature_switches_mark_widgets_and_actions_off(): void
    {
        config([
            'legalworkspace.features.billing' => false,
            'legalworkspace.features.messaging' => false,
            'legalworkspace.features.court_tracker' => false,
            'legalworkspace.features.chambers' => false,
        ]);
        $headers = $this->bearer($this->practiceOwner());

        $widgets = $this->widgets($headers);
        foreach (['income_summary' => 'billing', 'unread_messages' => 'messaging', 'court_tracker' => 'court_tracker', 'chambers' => 'chambers'] as $key => $module) {
            $this->assertSame(['available' => false, 'module' => $module, 'reason' => 'feature_off'],
                array_intersect_key($widgets[$key], array_flip(['available', 'module', 'reason'])), $key);
        }
        $actions = $this->actions($headers);
        $this->assertSame('feature_off', $actions['record_income']['reason']);
        $this->assertSame('feature_off', $actions['new_message']['reason']);

        $client = $this->bearer($this->makeUser(PlatformRole::Client));
        $this->assertSame('feature_off', $this->widgets($client)['my_fees']['reason']);
        $this->assertSame('feature_off', $this->widgets($client)['unread_messages']['reason']);
    }

    public function test_unavailable_widgets_may_stay_in_the_layout(): void
    {
        config(['legalworkspace.features.billing' => false]);
        $headers = $this->bearer($this->practiceOwner());

        $this->withHeaders($headers)->patchJson('/api/v1/account/preferences', ['dashboard' => ['widgets' => [['key' => 'pending_fees', 'visible' => true]]]])
            ->assertOk()
            ->assertJsonPath('data.dashboard.widgets.0', ['key' => 'pending_fees', 'visible' => true, 'available' => false, 'module' => 'billing', 'reason' => 'feature_off']);
    }
}
