<?php

namespace Tests\Feature\Referrals;

use App\Enums\ReferralRewardStatus;
use App\Models\AdminAuditLog;
use App\Models\AiUsageAdjustment;
use App\Models\ReferralReward;
use App\Models\ReferralSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 (D13): Super Admin settings, campaigns, lists, analytics, revoke and export; user history masking; permissions. */
class ReferralAdminTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, PracticeTestHelpers, ReferralTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Carbon::setTestNow('2026-12-12 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function settingsBody(array $overrides = []): array
    {
        return [
            'enabled' => true,
            'referrer_reward_type' => 'extra_ai', 'referrer_reward_value' => 25,
            'referee_reward_type' => 'extra_days', 'referee_reward_value' => 7,
            'qualification_rule' => 'verified_phone_and_cases', 'qualification_min_cases' => 1,
            'eligible_referee_roles' => ['advocate'], 'reward_expiry_days' => 30, 'max_rewards_per_referrer' => 10,
            ...$overrides,
        ];
    }

    /** @return array{0: User, 1: User} */
    private function rewardedPair(): array
    {
        $referrer = $this->advocate(['name' => 'Arjun Mehta', 'email' => 'arjun@example.test', 'phone' => '+919811111111']);
        $referee = $this->makeActive($this->registerWith($this->codeOf($referrer), ['name' => 'Neha Verma Sharma', 'email' => 'neha@example.test']));
        $this->subscribe($referee, endsAt: now()->addDays(5));
        $this->qualify();

        return [$referrer, $referee];
    }

    public function test_settings_need_view_edit_and_reauth_and_are_validated_and_audited(): void
    {
        $viewer = $this->adminWith(['referrals.view']);
        $editor = $this->adminWith(['referrals.view', 'referrals.edit']);

        $this->asAdmin($viewer)->getJson('/api/v1/admin/referrals/settings')->assertOk()
            ->assertJsonPath('data.enabled', false)->assertJsonPath('data.options.reward_types', ['discount_coupon', 'extra_days', 'extra_ai', 'feature_access']);
        $this->asAdmin($viewer)->putJson('/api/v1/admin/referrals/settings', $this->settingsBody())->assertForbidden();
        $this->asAdmin($editor, reauth: false)->putJson('/api/v1/admin/referrals/settings', $this->settingsBody())
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');

        $this->asAdmin($editor)->putJson('/api/v1/admin/referrals/settings', $this->settingsBody(['referrer_reward_value' => 0]))
            ->assertUnprocessable()->assertJsonValidationErrors('referrer_reward_value');
        $this->asAdmin($editor)->putJson('/api/v1/admin/referrals/settings', $this->settingsBody(['referrer_reward_type' => 'discount_coupon', 'referrer_reward_value' => 150]))
            ->assertUnprocessable()->assertJsonValidationErrors('referrer_reward_value');
        $this->asAdmin($editor)->putJson('/api/v1/admin/referrals/settings', $this->settingsBody(['referee_reward_type' => 'feature_access', 'reward_feature_key' => 'case_management']))
            ->assertUnprocessable()->assertJsonValidationErrors('reward_feature_key');
        $this->asAdmin($editor)->putJson('/api/v1/admin/referrals/settings', $this->settingsBody(['referrer_reward_type' => 'cash']))->assertUnprocessable();
        $this->asAdmin($editor)->putJson('/api/v1/admin/referrals/settings', $this->settingsBody(['starts_at' => '2026-12-20', 'ends_at' => '2026-12-10']))->assertUnprocessable();

        $this->asAdmin($editor)->putJson('/api/v1/admin/referrals/settings', $this->settingsBody(['reason' => 'Launch']))->assertOk()
            ->assertJsonPath('data.enabled', true)->assertJsonPath('data.open', true)->assertJsonPath('data.referrer_reward_type', 'extra_ai');
        $this->assertSame(1, ReferralSetting::query()->count());
        $entry = AdminAuditLog::query()->where('action', 'referrals.settings_updated')->sole();
        $this->assertSame('Launch', $entry->reason);
        $this->assertSame(25, $entry->changes['after']['referrer_reward_value']);

        // A user without referral permissions cannot see anything.
        $other = $this->adminWith(['analytics.view']);
        $this->asAdmin($other)->getJson('/api/v1/admin/referrals/settings')->assertForbidden();
        $this->asAdmin($other)->getJson('/api/v1/admin/referrals')->assertForbidden();
        $advocate = $this->advocate();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/admin/referrals')->assertForbidden();
    }

    public function test_campaigns_are_created_and_edited_not_deleted(): void
    {
        $editor = $this->adminWith(['referrals.view', 'referrals.edit']);
        $uuid = $this->asAdmin($editor)->postJson('/api/v1/admin/referrals/campaigns', [
            'name' => 'Diwali', 'starts_at' => '2026-12-01T00:00:00Z', 'ends_at' => '2026-12-31T00:00:00Z', 'max_rewarded_referrals' => 100,
        ])->assertCreated()->assertJsonPath('data.running', true)->json('data.uuid');
        $this->asAdmin($editor)->patchJson("/api/v1/admin/referrals/campaigns/{$uuid}", ['is_active' => false])->assertOk()->assertJsonPath('data.running', false);
        $this->asAdmin($editor)->patchJson("/api/v1/admin/referrals/campaigns/{$uuid}", ['ends_at' => '2026-11-01T00:00:00Z'])->assertUnprocessable();
        $this->asAdmin($editor)->deleteJson("/api/v1/admin/referrals/campaigns/{$uuid}")->assertStatus(405);
        $this->asAdmin($editor)->getJson('/api/v1/admin/referrals/campaigns')->assertOk()->assertJsonPath('data.items.0.counts.registrations', 0);
        $this->assertSame(2, AdminAuditLog::query()->whereIn('action', ['referrals.campaign_created', 'referrals.campaign_updated'])->count());
    }

    public function test_lists_analytics_and_masking(): void
    {
        $this->enableProgram(['referrer_reward_type' => 'extra_ai', 'referrer_reward_value' => 25, 'referee_reward_type' => 'extra_days', 'referee_reward_value' => 7]);
        [$referrer, $referee] = $this->rewardedPair();
        $rejected = $this->registerWith($this->codeOf($referrer), ['email' => 'arjun+x@example.test', 'name' => 'Arjun Two']);
        $viewer = $this->adminWith(['referrals.view']);

        $list = $this->asAdmin($viewer)->getJson('/api/v1/admin/referrals')->assertOk()->assertJsonPath('data.pagination.total', 2)->json('data.items');
        $row = collect($list)->firstWhere('referee.uuid', $referee->uuid);
        $this->assertSame('rewarded', $row['status']);
        $this->assertSame('Neha S.', $row['referee']['name']);
        $this->assertSame('Arjun M.', $row['referrer']['name']);
        $this->assertCount(2, $row['rewards']);
        $json = json_encode($list);
        foreach (['neha@example.test', 'arjun@example.test', '+919811111111', $referee->phone, 'Sharma', '"id"'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->asAdmin($viewer)->getJson('/api/v1/admin/referrals?status=rejected')->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.rejection_reason', 'same_email');
        $this->asAdmin($viewer)->getJson('/api/v1/admin/referrals?from=2026-12-13')->assertJsonPath('data.pagination.total', 0);
        $this->asAdmin($viewer)->getJson('/api/v1/admin/referrals?status=nope')->assertUnprocessable();

        $report = $this->asAdmin($viewer)->getJson('/api/v1/admin/referrals/analytics?from=2026-12-01&to=2026-12-12')->assertOk()->json('data');
        $this->assertSame(2, $report['totals']['registrations']);
        $this->assertSame(1, $report['totals']['rewarded']);
        $this->assertSame(1, $report['totals']['rejected']);
        $this->assertEquals(50.0, $report['totals']['conversion_percent']);
        $this->assertSame(2, $report['totals']['rewards_granted']);
        $this->assertSame('Arjun M.', $report['top_referrers'][0]['user']['name']);
        $this->assertSame(1, $report['top_referrers'][0]['qualified']);
        $this->assertSame(['same_email' => 1], $report['rejection_reasons']);
        $this->assertCount(12, $report['by_day']);
        $this->assertSame(2, collect($report['by_day'])->firstWhere('date', '2026-12-12')['registrations']);
        $this->assertNull($report['by_campaign'][0]['campaign']);
        $this->asAdmin($viewer)->getJson('/api/v1/admin/referrals/analytics?from=2020-01-01&to=2026-12-12')->assertUnprocessable();

        $rewards = $this->asAdmin($viewer)->getJson('/api/v1/admin/referrals/rewards?status=granted')->assertOk()->json('data');
        $this->assertSame(2, $rewards['pagination']['total']);

        // The referrer's own history: masked names, no reasons, no contacts.
        $mine = $this->withHeaders($this->bearer($referrer))->getJson('/api/v1/billing/referral/referrals')->assertOk()->json('data.items');
        $this->assertSame(['Arjun T.', 'Neha S.'], collect($mine)->pluck('referee')->sort()->values()->all());
        $this->assertStringNotContainsString('same_email', json_encode($mine));
        $this->assertStringNotContainsString('neha@example.test', json_encode($mine));
        $this->withHeaders($this->bearer($referrer))->getJson('/api/v1/billing/referral/rewards')->assertOk()
            ->assertJsonPath('data.items.0.type', 'extra_ai')->assertJsonPath('data.items.0.beneficiary', 'referrer');
        $this->withHeaders($this->bearer($referrer))->getJson('/api/v1/billing/referral')->assertOk()
            ->assertJsonPath('data.counts.invited', 2)->assertJsonPath('data.counts.qualified', 1)->assertJsonPath('data.counts.rewards_granted', 1);
        $this->withHeaders($this->bearer($referee))->getJson('/api/v1/billing/referral/rewards')->assertOk()
            ->assertJsonPath('data.items.0.type', 'extra_days')->assertJsonPath('data.items.0.beneficiary', 'referee');
    }

    public function test_revoke_needs_reauth_and_a_reason_takes_back_extra_ai_and_is_audited(): void
    {
        $this->enableProgram(['referrer_reward_type' => 'extra_ai', 'referrer_reward_value' => 25]);
        [$referrer] = $this->rewardedPair();
        $reward = ReferralReward::query()->where('user_id', $referrer->id)->sole();
        $viewer = $this->adminWith(['referrals.view']);
        $editor = $this->adminWith(['referrals.view', 'referrals.edit']);
        $url = "/api/v1/admin/referrals/rewards/{$reward->uuid}/revoke";

        $this->asAdmin($viewer)->postJson($url, ['reason' => 'Fake account'])->assertForbidden();
        $this->asAdmin($editor, reauth: false)->postJson($url, ['reason' => 'Fake account'])->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($editor)->postJson($url, [])->assertUnprocessable();
        $this->asAdmin($editor)->postJson($url, ['reason' => 'Fake account'])->assertOk()
            ->assertJsonPath('data.status', 'revoked')->assertJsonPath('data.benefit_reversed', true)->assertJsonPath('data.value', 25);
        $this->assertNotNull(AiUsageAdjustment::query()->where('user_id', $referrer->id)->sole()->cancelled_at);
        $this->assertSame(ReferralRewardStatus::Revoked, $reward->fresh()->status);
        $this->assertSame('Fake account', AdminAuditLog::query()->where('action', 'referrals.reward_revoked')->sole()->reason);
        $this->asAdmin($editor)->postJson($url, ['reason' => 'Again'])->assertStatus(409)->assertJsonPath('code', 'reward_not_revocable');

        // There is no route to edit a reward's value.
        $this->asAdmin($editor)->patchJson("/api/v1/admin/referrals/rewards/{$reward->uuid}", ['value' => 999])->assertStatus(404);
        $this->assertSame(25, $reward->fresh()->value);
    }

    public function test_csv_export_needs_analytics_export_and_reauth_and_guards_formulas(): void
    {
        $this->enableProgram();
        $referrer = $this->advocate(['name' => '=cmd Mehta']);
        $this->registerWith($this->codeOf($referrer), ['name' => '+Neha Sharma']);
        $viewer = $this->adminWith(['referrals.view']);
        $exporter = $this->adminWith(['referrals.view', 'analytics.export']);

        $this->asAdmin($viewer)->get('/api/v1/admin/referrals/export')->assertForbidden();
        $this->asAdmin($exporter, reauth: false)->getJson('/api/v1/admin/referrals/export')->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $csv = $this->asAdmin($exporter)->get('/api/v1/admin/referrals/export?status=registered')->assertOk()->streamedContent();
        $this->assertStringStartsWith('registered_at,referral,referrer', $csv);
        $this->assertStringContainsString("'=cmd M.", $csv);
        $this->assertStringContainsString("'+Neha S.", $csv);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'referrals.export')->count());
    }
}
