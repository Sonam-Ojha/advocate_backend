<?php

namespace Tests\Feature\Admin;

use App\Enums\AdvocateVerificationStatus;
use App\Enums\PlatformRole;
use App\Models\AdminAuditLog;
use App\Models\AdvocateProfile;
use App\Models\FeatureOverride;
use App\Models\FeatureSettingChange;
use App\Models\User;
use App\Services\Features\FeatureGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AiTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 16, D5: feature control — global switch, user / role / plan overrides, verification, history, cache, API refusals. */
class FeatureControlTest extends TestCase
{
    use AdminTestHelpers, AiTestHelpers, AuthTestHelpers, BillingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    /** @param  array<string, mixed>  $data */
    private function patchFeature(User $admin, string $key, array $data)
    {
        return $this->asAdmin($admin)->patchJson("/api/v1/admin/features/{$key}", [...$data, 'reason' => $data['reason'] ?? 'Owner decision']);
    }

    /** @param  array<string, mixed>  $data */
    private function addOverride(User $admin, string $key, array $data)
    {
        return $this->asAdmin($admin)->postJson("/api/v1/admin/features/{$key}/overrides", [...$data, 'reason' => 'Pilot group']);
    }

    private function state(string $key, User $user): array
    {
        return app(FeatureGate::class)->state($key, $user->fresh());
    }

    public function test_the_list_shows_every_registry_key_with_its_env_default_and_what_can_be_switched(): void
    {
        $admin = $this->ownerAdmin();
        $list = $this->asAdmin($admin)->getJson('/api/v1/admin/features')->assertOk();

        $this->assertSame(array_keys(config('legalworkspace.features')), array_column($list->json('data.features'), 'key'));
        $network = collect($list->json('data.features'))->firstWhere('key', 'network');
        $this->assertTrue($network['controllable']);
        $this->assertTrue($network['enabled']);
        $this->assertSame('default', $network['source']);
        $this->assertNull($network['setting']);
        $this->assertFalse(collect($list->json('data.features'))->firstWhere('key', 'case_management')['controllable']);

        // A key the server does not check cannot be switched; unknown keys do not exist.
        $this->patchFeature($admin, 'case_management', ['enabled' => false])->assertStatus(422)->assertJsonPath('code', 'feature_not_controllable');
        $this->patchFeature($admin, 'nope', ['enabled' => false])->assertNotFound();
        $this->patchFeature($admin, 'network', [])->assertUnprocessable()->assertJsonValidationErrors('enabled');
        $this->asAdmin($admin)->patchJson('/api/v1/admin/features/network', ['enabled' => false])->assertUnprocessable()->assertJsonValidationErrors('reason');
    }

    public function test_global_off_applies_on_the_next_request_and_a_direct_api_call_cannot_bypass_it(): void
    {
        $admin = $this->ownerAdmin();
        $advocate = $this->practiceOwner();
        $client = $this->makeUser(PlatformRole::Client);

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/network/advocates')->assertOk();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.features.network', ['enabled' => true, 'reason' => null]);

        $this->patchFeature($admin, 'network', ['enabled' => false])->assertOk()
            ->assertJsonPath('data.enabled', false)->assertJsonPath('data.source', 'global')->assertJsonPath('data.env_default', true);

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/network/advocates')->assertNotFound()->assertJsonPath('code', 'feature_disabled');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')
            ->assertJsonPath('data.features.network', ['enabled' => false, 'reason' => 'disabled']);
        $this->getJson('/api/v1/config')->assertJsonPath('data.features.network', false);

        // AI off: the service refuses a turn even when called directly; the dashboard and status say so.
        $this->useMockAi();
        $this->patchFeature($admin, 'ai_assistant', ['enabled' => false])->assertOk();
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['content' => 'Hello'])
            ->assertForbidden()->assertJsonPath('code', 'ai_disabled');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/ai/status')->assertJsonPath('data.reason', 'disabled');

        // Billing off for clients too.
        $this->patchFeature($admin, 'billing', ['enabled' => false])->assertOk();
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/my/fees')->assertNotFound()->assertJsonPath('code', 'feature_disabled');

        // Back to the .env default.
        $this->patchFeature($admin, 'network', ['enabled' => null])->assertOk()->assertJsonPath('data.source', 'default');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/network/advocates')->assertOk();
    }

    public function test_user_override_beats_role_override_beats_plan_override_and_global_off_beats_everything(): void
    {
        $admin = $this->ownerAdmin();
        $plan = $this->billingPlan();
        $advocate = $this->practiceOwner();
        $other = $this->practiceOwner();
        $this->subscribe($advocate, $plan);
        $this->subscribe($other, $plan);

        // Plan override: everyone on the plan loses the feature.
        $this->addOverride($admin, 'network', ['scope' => 'plan', 'target' => $plan->uuid, 'enabled' => false])->assertCreated()
            ->assertJsonPath('data.target.type', 'plan')->assertJsonPath('data.target.uuid', $plan->uuid);
        $this->assertSame(['enabled' => false, 'reason' => 'restricted', 'source' => 'plan'], $this->state('network', $advocate));
        $this->withHeaders($this->bearer($other))->getJson('/api/v1/network/advocates')->assertNotFound()->assertJsonPath('code', 'feature_disabled');

        // Role override beats the plan override.
        $this->addOverride($admin, 'network', ['scope' => 'role', 'target' => 'advocate', 'enabled' => true])->assertCreated();
        $this->assertSame(['enabled' => true, 'reason' => null, 'source' => 'role'], $this->state('network', $advocate));

        // User override beats the role override (only for that person).
        $this->addOverride($admin, 'network', ['scope' => 'user', 'target' => $advocate->uuid, 'enabled' => false])->assertCreated();
        $this->assertSame(['enabled' => false, 'reason' => 'restricted', 'source' => 'user'], $this->state('network', $advocate));
        $this->assertSame('role', $this->state('network', $other)['source']);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/network/advocates')->assertNotFound();
        $this->withHeaders($this->bearer($other))->getJson('/api/v1/network/advocates')->assertOk();

        // A user override "on" does not survive global off.
        $this->addOverride($admin, 'network', ['scope' => 'user', 'target' => $advocate->uuid, 'enabled' => true])->assertCreated();
        $this->assertSame(1, FeatureOverride::query()->where('scope', 'user')->count(), 'the same target replaces its override');
        $this->assertSame('user', $this->state('network', $advocate)['source']);
        $this->patchFeature($admin, 'network', ['enabled' => false])->assertOk();
        $this->assertSame(['enabled' => false, 'reason' => 'disabled', 'source' => 'global'], $this->state('network', $advocate));

        // The preview shows the deciding source for one account.
        $this->patchFeature($admin, 'network', ['enabled' => true])->assertOk();
        $preview = $this->asAdmin($admin)->getJson("/api/v1/admin/features/preview?user={$advocate->uuid}")->assertOk();
        $network = collect($preview->json('data.features'))->firstWhere('key', 'network');
        $this->assertSame(['enabled' => true, 'reason' => null, 'source' => 'user'], [
            'enabled' => $network['enabled'], 'reason' => $network['reason'], 'source' => $network['source'],
        ]);

        // Counts in the list.
        $row = collect($this->asAdmin($admin)->getJson('/api/v1/admin/features')->json('data.features'))->firstWhere('key', 'network');
        $this->assertSame(['user' => ['total' => 1, 'active' => 1], 'role' => ['total' => 1, 'active' => 1], 'plan' => ['total' => 1, 'active' => 1]], $row['overrides']);
    }

    public function test_a_role_override_for_clients_and_an_expired_override(): void
    {
        $admin = $this->ownerAdmin();
        $client = $this->makeUser(PlatformRole::Client);
        $advocate = $this->practiceOwner();

        $this->addOverride($admin, 'messaging', ['scope' => 'role', 'target' => 'client', 'enabled' => false])->assertCreated();
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/chat/conversations')->assertNotFound()->assertJsonPath('code', 'feature_disabled');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/chat/conversations')->assertOk();

        $override = $this->addOverride($admin, 'messaging', [
            'scope' => 'user', 'target' => $advocate->uuid, 'enabled' => false, 'expires_at' => now()->addDay()->toIso8601String(),
        ])->assertCreated()->json('data.uuid');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/chat/conversations')->assertNotFound();

        Carbon::setTestNow(now()->addDays(2));
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/chat/conversations')->assertOk();
        $this->asAdmin($admin)->getJson('/api/v1/admin/features/messaging/overrides?active=1')->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.target', ['type' => 'role', 'role' => 'client']);
        $this->asAdmin($admin)->getJson('/api/v1/admin/features/messaging/overrides')->assertJsonCount(2, 'data.items');

        // Removing needs a reason; then the history keeps every step.
        $this->asAdmin($admin)->deleteJson("/api/v1/admin/features/overrides/{$override}")->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->asAdmin($admin)->deleteJson("/api/v1/admin/features/overrides/{$override}", ['reason' => 'Pilot over'])->assertOk();
        $this->asAdmin($admin)->deleteJson("/api/v1/admin/features/overrides/{$override}", ['reason' => 'Pilot over'])->assertNotFound();
        Carbon::setTestNow();
    }

    public function test_requires_verification_refuses_unverified_advocates_with_403(): void
    {
        $admin = $this->ownerAdmin();
        $unverified = $this->practiceOwner();
        $verified = $this->practiceOwner();
        $profile = $verified->advocateProfile ?? new AdvocateProfile;
        $profile->forceFill(['user_id' => $verified->id, 'verification_status' => AdvocateVerificationStatus::Verified])->save();

        $this->patchFeature($admin, 'network', ['requires_verification' => true])->assertOk()->assertJsonPath('data.requires_verification', true);

        $this->withHeaders($this->bearer($unverified))->getJson('/api/v1/network/advocates')
            ->assertForbidden()->assertJsonPath('code', 'verification_required');
        $this->withHeaders($this->bearer($unverified))->getJson('/api/v1/auth/me')
            ->assertJsonPath('data.features.network', ['enabled' => false, 'reason' => 'verification_required']);
        $this->withHeaders($this->bearer($verified))->getJson('/api/v1/network/advocates')->assertOk();
    }

    public function test_history_audit_and_cache_versioning(): void
    {
        $admin = $this->ownerAdmin();
        $gate = app(FeatureGate::class);
        $this->assertTrue($gate->enabled('community'));

        $this->patchFeature($admin, 'community', ['enabled' => false, 'reason' => 'Moderation backlog'])->assertOk();
        // The same (long-lived) gate instance sees the change at once: the cache version changed.
        $this->assertFalse($gate->enabled('community'));
        $this->addOverride($admin, 'community', ['scope' => 'role', 'target' => 'advocate', 'enabled' => true])->assertCreated();

        $history = $this->asAdmin($admin)->getJson('/api/v1/admin/features/history?feature=community')->assertOk();
        $this->assertSame(['override_added', 'setting'], array_column($history->json('data.items'), 'change'));
        $history->assertJsonPath('data.items.1.before', ['enabled' => null, 'requires_verification' => false, 'beta' => false, 'coming_soon_en' => null, 'coming_soon_hi' => null])
            ->assertJsonPath('data.items.1.after', ['enabled' => false, 'requires_verification' => false, 'beta' => false, 'coming_soon_en' => null, 'coming_soon_hi' => null])
            ->assertJsonPath('data.items.1.reason', 'Moderation backlog')
            ->assertJsonPath('data.items.1.admin.uuid', $admin->uuid);
        $this->assertSame(2, FeatureSettingChange::query()->count());

        $audit = AdminAuditLog::query()->where('action', 'features.update')->sole();
        $this->assertSame('features', $audit->module);
        $this->assertSame('Moderation backlog', $audit->reason);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'features.override_added')->count());
        $this->assertStringNotContainsString('"id"', $history->getContent());
    }

    public function test_permissions_web_only_reauth_and_targets(): void
    {
        $viewer = $this->adminWith(['features.view']);
        $support = $this->adminWith('support_admin');
        $owner = $this->ownerAdmin();

        $this->asAdmin($support)->getJson('/api/v1/admin/features')->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->asAdmin($viewer)->getJson('/api/v1/admin/features')->assertOk();
        $this->patchFeature($viewer, 'network', ['enabled' => false])->assertForbidden()->assertJsonPath('meta.permission', 'features.edit');

        // Token requests never reach the console.
        $advocateAdmin = $this->practiceOwner();
        $this->adminWith(['features.view', 'features.edit'], $advocateAdmin);
        $this->withHeaders($this->bearer($advocateAdmin))->getJson('/api/v1/admin/features')->assertForbidden()->assertJsonPath('code', 'admin_web_only');

        // Re-authentication for changes.
        $this->asAdmin($owner, reauth: false)->patchJson('/api/v1/admin/features/network', ['enabled' => false, 'reason' => 'Test'])
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->assertTrue(app(FeatureGate::class)->enabled('network'));

        // Targets: an admin account, an unknown role or plan are refused.
        $this->addOverride($owner, 'network', ['scope' => 'user', 'target' => $owner->uuid, 'enabled' => false])->assertUnprocessable()->assertJsonValidationErrors('target');
        $this->addOverride($owner, 'network', ['scope' => 'role', 'target' => 'super_admin', 'enabled' => false])->assertUnprocessable();
        $this->addOverride($owner, 'network', ['scope' => 'plan', 'target' => '6f1c2d3e-4b5a-4c6d-8e7f-001122334455', 'enabled' => false])->assertUnprocessable();
        $this->addOverride($owner, 'network', ['scope' => 'team', 'target' => 'x', 'enabled' => false])->assertUnprocessable()->assertJsonValidationErrors('scope');
        $this->addOverride($owner, 'network', ['scope' => 'role', 'target' => 'client', 'enabled' => false, 'expires_at' => now()->subDay()->toIso8601String()])
            ->assertUnprocessable()->assertJsonValidationErrors('expires_at');
        $this->asAdmin($owner)->getJson('/api/v1/admin/features/preview?user=6f1c2d3e-4b5a-4c6d-8e7f-001122334455')->assertNotFound();
    }
}
