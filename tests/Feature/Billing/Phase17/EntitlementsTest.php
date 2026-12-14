<?php

namespace Tests\Feature\Billing\Phase17;

use App\Enums\PlanLimit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\ChamberTestHelpers;
use Tests\Support\DocumentTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 D3, D5: plan features and limits (middleware, upload size, storage), usage counts, complimentary plans. */
class EntitlementsTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, ChamberTestHelpers, DocumentTestHelpers, HearingTestHelpers, Phase17BillingHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->setUpDocuments();
        $this->enforceSubscriptions();
        $this->freezeNow('2026-12-15 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_new_premium_features_are_refused_when_the_plan_lacks_them(): void
    {
        $advocate = $this->practiceOwner();
        $this->activatePlan($advocate, $this->billingPlan(['features' => ['ai_assistant', 'chambers']]));
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson('/api/v1/courts', ['name' => 'Bombay High Court', 'type' => 'high_court', 'city' => 'Mumbai'])
            ->assertStatus(402)->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('meta.feature', 'court_tracker');
        $this->withHeaders($headers)->postJson('/api/v1/chat/groups', ['name' => 'Bar discussions', 'visibility' => 'public'])
            ->assertStatus(402)->assertJsonPath('meta.feature', 'groups');
        $this->withHeaders($headers)->getJson('/api/v1/finance/report')->assertStatus(402)->assertJsonPath('meta.feature', 'finance');
    }

    public function test_enforcement_off_ignores_plan_limits_and_features(): void
    {
        config(['legalworkspace.subscriptions.enforcement' => false]);
        $advocate = $this->practiceOwner();
        $this->activatePlan($advocate, $this->billingPlan(['features' => [], 'limits' => ['clients' => 0, 'groups' => 0]]));
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/clients', ['name' => 'Ravi Kumar', 'type' => 'individual', 'preferred_locale' => 'en'])
            ->assertCreated();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/usage')->assertOk()
            ->assertJsonPath('data.enforced', false)->assertJsonPath('data.usage.clients.limit', null);
    }

    public function test_group_and_chamber_seat_limits(): void
    {
        $advocate = $this->practiceOwner();
        $this->activatePlan($advocate, $this->billingPlan(['limits' => ['groups' => 1, 'chamber_members' => 1, 'junior_advocates' => 0]]));
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson('/api/v1/chat/groups', ['name' => 'Bar discussions', 'visibility' => 'public'])->assertCreated();
        $this->withHeaders($headers)->postJson('/api/v1/chat/groups', ['name' => 'Second group', 'visibility' => 'public'])
            ->assertStatus(402)->assertJsonPath('code', 'plan_limit_reached');

        $chamber = $this->chamberOf($advocate);
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/chambers/{$chamber->uuid}/invitations", ['contact' => '+919855555555', 'role' => 'junior_advocate'])
            ->assertStatus(402)->assertJsonPath('code', 'plan_limit_reached');
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/chambers/{$chamber->uuid}/invitations", ['contact' => '+919855555555', 'role' => 'advocate'])
            ->assertCreated();
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/chambers/{$chamber->uuid}/invitations", ['contact' => '+919866666666', 'role' => 'advocate'])
            ->assertStatus(402)->assertJsonPath('code', 'plan_limit_reached');

        $usage = $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/usage')->assertOk()->json('data.usage');
        $this->assertSame(PlanLimit::values(), array_keys($usage));
        $this->assertSame(['used' => 1, 'limit' => 1, 'remaining' => 0], $usage['groups']);
        $this->assertSame(1, $usage['chamber_members']['used']);
    }

    public function test_upload_size_and_storage_follow_the_plan(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        $plan = $this->billingPlan(['limits' => ['upload_mb' => 1, 'storage_mb' => 0]]);
        $this->activatePlan($advocate, $plan);
        $headers = $this->bearer($advocate);

        // Storage 0 MB: nothing more may be stored.
        $this->uploadTo($headers, $case, [$this->pdfFile()])->assertStatus(402)->assertJsonPath('code', 'plan_limit_reached');

        // Upload size: a file above the plan's 1 MB is refused by the DocumentFile rule.
        $plan->forceFill(['limits' => ['upload_mb' => 1, 'storage_mb' => 100]])->save();
        $plan->fresh()->currentVersion();
        $this->activatePlan($advocate, $plan->fresh(), null);
        $big = UploadedFile::fake()->create('big.pdf', 1500, 'application/pdf');
        $this->uploadTo($this->bearer($advocate), $case, [$big])->assertUnprocessable();
        $this->uploadTo($this->bearer($advocate), $case, [$this->pdfFile()])->assertCreated();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/usage')->assertOk()
            ->assertJsonPath('data.usage.storage_mb.used', 1)->assertJsonPath('data.usage.upload_mb.limit', 1);
    }

    public function test_complimentary_access_can_carry_a_plan_whose_entitlements_apply(): void
    {
        $plan = $this->billingPlan(['code' => 'basic', 'features' => ['ai_assistant'], 'limits' => ['clients' => 1]]);
        $advocate = $this->practiceOwner();
        $admin = $this->adminWith(['complimentary.view', 'complimentary.create', 'complimentary.edit']);

        $this->asAdmin($admin);
        $this->postJson("/api/v1/admin/billing/subscribers/{$advocate->uuid}/complimentary", [
            'type' => 'temporary', 'expires_at' => '2027-03-31', 'reason' => 'Bar association pilot', 'plan' => $plan->uuid,
        ])->assertCreated()->assertJsonPath('data.access.status', 'complimentary')->assertJsonPath('data.access.complimentary.plan.code', 'basic');

        $access = $this->access($advocate);
        $this->assertSame(['ai_assistant'], $access['features']);
        $this->assertSame(1, $access['limits']['clients']);

        // Removing the plan gives every feature again.
        $this->asAdmin($admin);
        $this->patchJson("/api/v1/admin/billing/subscribers/{$advocate->uuid}/complimentary", ['type' => 'temporary', 'expires_at' => '2027-03-31', 'plan' => null, 'reason' => 'Full access for the pilot'])
            ->assertOk()->assertJsonPath('data.access.complimentary.plan', null);
        $this->assertNull($this->access($advocate)['limits']['clients']);

        // An archived plan cannot be given.
        $plan->forceFill(['status' => 'archived', 'archived_at' => now()])->save();
        $this->asAdmin($admin);
        $this->patchJson("/api/v1/admin/billing/subscribers/{$advocate->uuid}/complimentary", ['type' => 'temporary', 'expires_at' => '2027-03-31', 'plan' => $plan->uuid, 'reason' => 'Basic again'])
            ->assertUnprocessable();
    }
}
