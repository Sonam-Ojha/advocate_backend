<?php

namespace Tests\Feature\Phase18;

use App\Services\Features\FeatureGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\PeopleTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 18 stage 2 (docs/PHASE_18_PLAN.md D8): coming soon, beta mode, plan view. */
class FeatureManagementTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, PeopleTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        app(FeatureGate::class)->flush();
    }

    public function test_beta_features_open_only_for_the_beta_list_and_show_coming_soon_labels(): void
    {
        config(['legalworkspace.features.community' => true]);
        $tester = $this->practiceOwner();
        $other = $this->practiceOwner();
        $admin = $this->adminWith(['features.view', 'features.edit']);

        $this->asAdmin($admin)->patchJson('/api/v1/admin/features/community', [
            'beta' => true, 'coming_soon_en' => 'Community 2.0 is coming', 'coming_soon_hi' => 'समुदाय 2.0 आ रहा है', 'reason' => 'Beta with ten advocates',
        ])->assertOk()->assertJsonPath('data.beta', true)->assertJsonPath('data.coming_soon_en', 'Community 2.0 is coming');
        $this->asAdmin($admin)->postJson('/api/v1/admin/features/community/overrides', ['scope' => 'user', 'target' => $tester->uuid, 'enabled' => true, 'reason' => 'Beta tester'])->assertCreated();
        // A role override does not open a beta feature.
        $this->asAdmin($admin)->postJson('/api/v1/admin/features/community/overrides', ['scope' => 'role', 'target' => 'advocate', 'enabled' => true, 'reason' => 'All advocates'])->assertCreated();

        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($tester))->getJson('/api/v1/auth/me')->assertJsonPath('data.features.community', ['enabled' => true, 'reason' => null]);
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($other))->getJson('/api/v1/auth/me')->assertJsonPath('data.features.community', ['enabled' => false, 'reason' => 'beta']);
        $this->getJson('/api/v1/config')->assertJsonPath('data.feature_labels.en.community', 'Community 2.0 is coming')
            ->assertJsonPath('data.feature_labels.hi.community', 'समुदाय 2.0 आ रहा है');

        // Out of beta: everyone has it, the label is no longer shown.
        $this->app['auth']->forgetGuards();
        $this->asAdmin($admin)->patchJson('/api/v1/admin/features/community', ['beta' => false, 'reason' => 'General release'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($other))->getJson('/api/v1/auth/me')->assertJsonPath('data.features.community.enabled', true);
        $this->assertSame([], app(FeatureGate::class)->comingSoonLabels('en'));
    }

    public function test_the_plan_matrix_lists_entitlements_and_switch_overrides(): void
    {
        $plan = $this->billingPlan(['features' => ['ai_assistant', 'chambers']]);
        $admin = $this->adminWith(['features.view', 'features.edit']);
        $this->asAdmin($admin)->postJson('/api/v1/admin/features/community/overrides', ['scope' => 'plan', 'target' => $plan->uuid, 'enabled' => false, 'reason' => 'Not in Basic'])->assertCreated();
        $row = collect($this->asAdmin($admin)->getJson('/api/v1/admin/features-matrix')->assertOk()->json('data.plans'))->firstWhere('uuid', $plan->uuid);
        $this->assertSame(['ai_assistant', 'chambers'], $row['entitlements']);
        $this->assertSame(['community' => false], $row['switch_overrides']);
    }
}
