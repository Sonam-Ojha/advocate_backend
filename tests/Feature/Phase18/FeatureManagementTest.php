<?php

namespace Tests\Feature\Phase18;

use App\Models\AdminAuditLog;
use App\Models\FeatureVote;
use App\Models\FeedbackItem;
use App\Models\User;
use App\Services\Features\FeatureGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\PeopleTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 18 stage 2 (docs/PHASE_18_PLAN.md D7, D8): feature board, votes, coming soon, beta mode, plan view. */
class FeatureManagementTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, PeopleTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        app(FeatureGate::class)->flush();
    }

    private function boardAdmin(): User
    {
        return $this->adminWith(['feature_board.view', 'feature_board.edit', 'features.view', 'features.edit', 'feedback.view']);
    }

    /** @return array<string, mixed> */
    private function item(array $fields = []): array
    {
        $this->app['auth']->forgetGuards();

        return $this->asAdmin($this->boardAdmin())->postJson('/api/v1/admin/feature-board', [
            'title_en' => 'Calendar sync', 'title_hi' => 'कैलेंडर सिंक', 'audience' => 'both', ...$fields,
        ])->assertCreated()->json('data');
    }

    public function test_people_see_items_for_their_role_and_vote_once(): void
    {
        $both = $this->item(['coming_soon' => true, 'expected' => '2027-03']);
        $clientsOnly = $this->item(['title_en' => 'Pay fees by UPI', 'audience' => 'clients']);
        $advocate = $this->practiceOwner();
        $client = $this->clientAccount();
        $this->app['auth']->forgetGuards();

        $list = $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/feature-board')->assertOk();
        $this->assertSame([$both['uuid']], array_column($list->json('data.items'), 'uuid'));
        $this->assertSame($both['uuid'], $list->json('data.coming_soon.0.uuid'));
        $this->withHeaders([...$this->bearer($advocate), 'X-Locale' => 'hi'])->getJson('/api/v1/feature-board')
            ->assertJsonPath('data.items.0.title', 'कैलेंडर सिंक');
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/feature-board/{$clientsOnly['uuid']}/vote")->assertNotFound();

        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/feature-board/{$both['uuid']}/vote")->assertOk()
            ->assertJsonPath('data.votes', 1)->assertJsonPath('data.voted', true);
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/feature-board/{$both['uuid']}/vote")->assertOk()
            ->assertJsonPath('data.votes', 1);
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($client))->postJson("/api/v1/feature-board/{$both['uuid']}/vote")->assertJsonPath('data.votes', 2);
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/feature-board')->assertJsonCount(2, 'data.items');
        $this->withHeaders($this->bearer($client))->deleteJson("/api/v1/feature-board/{$both['uuid']}/vote")->assertJsonPath('data.votes', 1);

        // Released items take no more votes; the console sees counts by role, never names.
        $this->app['auth']->forgetGuards();
        $admin = $this->boardAdmin();
        $detail = $this->asAdmin($admin)->postJson("/api/v1/admin/feature-board/{$both['uuid']}/status", ['status' => 'released', 'reason' => 'Shipped in 1.4'])
            ->assertOk()->assertJsonPath('data.coming_soon', false)->assertJsonPath('data.votes_by_role', ['advocates' => 1, 'clients' => 0])->json('data');
        $this->assertNotNull($detail['released_at']);
        $this->assertArrayNotHasKey('voters', $detail);
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($advocate))->deleteJson("/api/v1/feature-board/{$both['uuid']}/vote")->assertOk();
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/feature-board/{$both['uuid']}/vote")->assertUnprocessable()
            ->assertJsonPath('code', 'not_votable');
        $this->assertTrue(AdminAuditLog::query()->where('action', 'feature_board.status')->where('reason', 'Shipped in 1.4')->exists());
    }

    public function test_merging_moves_votes_without_counting_anyone_twice(): void
    {
        $a = $this->item(['title_en' => 'Dark mode']);
        $b = $this->item(['title_en' => 'Night theme']);
        [$u1, $u2, $u3] = [$this->practiceOwner(), $this->practiceOwner(), $this->practiceOwner()];
        $this->app['auth']->forgetGuards();
        foreach ([[$u1, $a], [$u2, $a], [$u2, $b], [$u3, $b]] as [$user, $item]) {
            $this->app['auth']->forgetGuards();
            $this->withHeaders($this->bearer($user))->postJson("/api/v1/feature-board/{$item['uuid']}/vote")->assertOk();
        }

        $this->app['auth']->forgetGuards();
        $admin = $this->boardAdmin();
        $this->asAdmin($admin)->postJson("/api/v1/admin/feature-board/{$a['uuid']}/merge", ['into' => $a['uuid'], 'reason' => 'Same'])->assertUnprocessable();
        $this->asAdmin($admin)->postJson("/api/v1/admin/feature-board/{$a['uuid']}/merge", ['into' => $b['uuid'], 'reason' => 'Duplicate'])
            ->assertOk()->assertJsonPath('data.uuid', $b['uuid'])->assertJsonPath('data.votes', 3);
        $this->assertSame(3, FeatureVote::query()->count());
        $this->asAdmin($admin)->getJson("/api/v1/admin/feature-board/{$a['uuid']}")->assertJsonPath('data.status', 'merged')
            ->assertJsonPath('data.merged_into', $b['uuid']);
        $this->asAdmin($admin)->postJson("/api/v1/admin/feature-board/{$a['uuid']}/status", ['status' => 'open', 'reason' => 'Undo'])
            ->assertUnprocessable()->assertJsonPath('code', 'use_merge');

        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($u1))->getJson('/api/v1/feature-board')->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.voted', true);
    }

    public function test_a_feedback_item_can_be_promoted_and_permissions_apply(): void
    {
        $author = $this->practiceOwner();
        $feedback = FeedbackItem::query()->create([
            'user_id' => $author->id, 'requester_role' => 'advocate', 'type' => 'feature_request', 'category' => 'general',
            'title' => 'Export diary to PDF', 'description' => 'Weekly diary as a PDF.',
        ]);
        $admin = $this->boardAdmin();
        $this->asAdmin($admin)->postJson("/api/v1/admin/feedback/{$feedback->uuid}/promote", ['coming_soon' => true])->assertCreated()
            ->assertJsonPath('data.title_en', 'Export diary to PDF')->assertJsonPath('data.source_feedback.uuid', $feedback->uuid);
        $this->assertTrue(AdminAuditLog::query()->where('action', 'feature_board.promoted')->exists());
        $this->asAdmin($admin)->getJson('/api/v1/admin/feature-board?coming_soon=1')->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.summary.coming_soon', 1);

        $this->app['auth']->forgetGuards();
        $viewer = $this->adminWith(['feature_board.view']);
        $this->asAdmin($viewer)->getJson('/api/v1/admin/feature-board')->assertOk();
        $this->asAdmin($viewer)->postJson('/api/v1/admin/feature-board', ['title_en' => 'Nope'])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($author))->getJson('/api/v1/admin/feature-board')->assertForbidden();
    }

    public function test_beta_features_open_only_for_the_beta_list_and_show_coming_soon_labels(): void
    {
        config(['legalworkspace.features.community' => true]);
        $tester = $this->practiceOwner();
        $other = $this->practiceOwner();
        $admin = $this->boardAdmin();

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
        $admin = $this->boardAdmin();
        $this->asAdmin($admin)->postJson('/api/v1/admin/features/network/overrides', ['scope' => 'plan', 'target' => $plan->uuid, 'enabled' => false, 'reason' => 'Not in Basic'])->assertCreated();
        $row = collect($this->asAdmin($admin)->getJson('/api/v1/admin/features-matrix')->assertOk()->json('data.plans'))->firstWhere('uuid', $plan->uuid);
        $this->assertSame(['ai_assistant', 'chambers'], $row['entitlements']);
        $this->assertSame(['network' => false], $row['switch_overrides']);
    }
}
