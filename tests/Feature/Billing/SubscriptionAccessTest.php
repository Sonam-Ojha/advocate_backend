<?php

namespace Tests\Feature\Billing;

use App\Enums\BillingAuditType;
use App\Enums\ChamberPermission;
use App\Enums\MembershipRole;
use App\Enums\PlanFeature;
use App\Enums\PlatformRole;
use App\Models\AiConversation;
use App\Models\BillingAudit;
use App\Models\Client;
use App\Models\Hearing;
use App\Models\LegalCase;
use App\Models\NotificationDelivery;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Support\AiTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\ChamberTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 11: access states (trial, active, grace, expired), read-only mode
 * enforced at the API, premium features and plan limits.
 */
class SubscriptionAccessTest extends TestCase
{
    use AiTestHelpers, AuthTestHelpers, BillingTestHelpers, ChamberTestHelpers, HearingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function newClient(): array
    {
        return ['name' => 'Asha Verma', 'type' => 'individual', 'phone' => '+919811100001', 'preferred_locale' => 'en'];
    }

    public function test_without_enforcement_everyone_keeps_full_access_and_no_trial_starts(): void
    {
        $advocate = $this->practiceOwner();
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson('/api/v1/clients', $this->newClient())->assertCreated();
        $this->withHeaders($headers)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.subscription.enforced', false)
            ->assertJsonPath('data.subscription.mode', 'full')
            ->assertJsonPath('data.subscription.status', 'none')
            ->assertJsonPath('data.subscription.features', PlanFeature::values());

        $this->assertSame(0, Subscription::query()->count());
    }

    public function test_a_new_advocate_gets_one_free_trial_when_subscriptions_are_enforced(): void
    {
        $this->enforceSubscriptions(trialDays: 14);
        $advocate = $this->practiceOwner();
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->getJson('/api/v1/billing/subscription')->assertOk()
            ->assertJsonPath('data.access.status', 'trial')
            ->assertJsonPath('data.access.mode', 'full')
            ->assertJsonPath('data.access.days_left', 14)
            ->assertJsonPath('data.access.features', PlanFeature::values())
            ->assertJsonPath('data.subscription.source', 'trial');
        $this->withHeaders($headers)->postJson('/api/v1/clients', $this->newClient())->assertCreated();

        $this->assertSame(1, Subscription::query()->where('user_id', $advocate->id)->count());
        $this->assertSame(1, BillingAudit::query()->where('type', BillingAuditType::TrialStarted)->count());

        // After the trial there is no second one.
        Carbon::setTestNow(now()->addDays(15));
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/subscription')
            ->assertJsonPath('data.access.status', 'expired')->assertJsonPath('data.access.mode', 'read_only');
        $this->assertSame(1, Subscription::query()->count());
    }

    public function test_no_trial_means_read_only_until_a_subscription_exists(): void
    {
        $this->enforceSubscriptions(trial: false);
        $advocate = $this->practiceOwner();
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->getJson('/api/v1/auth/me')
            ->assertJsonPath('data.subscription.status', 'none')->assertJsonPath('data.subscription.mode', 'read_only');
        $this->withHeaders($headers)->postJson('/api/v1/clients', $this->newClient())
            ->assertStatus(402)->assertJsonPath('code', 'subscription_read_only')->assertJsonPath('meta.status', 'none');
        $this->assertSame(0, Subscription::query()->count());
    }

    public function test_read_only_mode_allows_viewing_and_export_but_no_changes(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate, ['name' => 'Ravi Kumar']);
        $case = $this->caseOf($advocate, [$client], ['title' => 'Kumar v. State']);

        $this->enforceSubscriptions();
        $this->trial($advocate, now()->subDay());
        $headers = $this->bearer($advocate);

        // Viewing existing clients, cases, hearings, documents and tasks keeps working.
        foreach (['clients', "clients/{$client->uuid}", 'cases', "cases/{$case->uuid}", 'hearings', 'documents', 'tasks', 'ai/conversations'] as $path) {
            $this->withHeaders($headers)->getJson("/api/v1/{$path}")->assertOk();
        }

        // Creating, editing and deleting is refused.
        $this->withHeaders($headers)->postJson('/api/v1/clients', $this->newClient())
            ->assertStatus(402)->assertJsonPath('code', 'subscription_read_only')->assertJsonPath('meta.status', 'expired');
        $this->withHeaders($headers)->patchJson("/api/v1/clients/{$client->uuid}", ['name' => 'Changed'])->assertStatus(402);
        $this->withHeaders($headers)->postJson("/api/v1/cases/{$case->uuid}/archive")->assertStatus(402);
        $this->withHeaders($headers)->postJson("/api/v1/cases/{$case->uuid}/hearings", ['hearing_date' => now()->addWeek()->toDateString()])->assertStatus(402);
        $this->withHeaders($headers)->postJson('/api/v1/tasks', ['title' => 'File reply'])->assertStatus(402);
        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => 'Hello'])
            ->assertStatus(402)->assertJsonPath('code', 'subscription_read_only');

        $this->assertSame('Ravi Kumar', $client->fresh()->name);
        $this->assertNull($case->fresh()->archived_at);
        $this->assertSame(1, Client::query()->count());
        $this->assertSame(0, AiConversation::query()->count());

        // Secure export of the advocate's own data.
        $export = $this->withHeaders($headers)->get('/api/v1/billing/export')->assertOk();
        $this->assertStringContainsString('attachment; filename="practice-export-', (string) $export->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $export->headers->get('Cache-Control'));
        $data = json_decode($export->getContent(), true);
        $this->assertSame(['clients' => 1, 'cases' => 1, 'case_notes' => 0, 'hearings' => 0, 'tasks' => 0, 'documents' => 0], $data['counts']);
        $this->assertSame('Ravi Kumar', $data['clients'][0]['name']);
        $this->assertSame('Kumar v. State', $data['cases'][0]['title']);
        $this->assertSame(1, BillingAudit::query()->where('type', BillingAuditType::DataExported)->where('user_id', $advocate->id)->count());

        // Nothing was deleted because of the expiry.
        $this->assertSame(1, LegalCase::query()->count());
    }

    public function test_every_write_endpoint_refuses_a_read_only_advocate_when_called_directly(): void
    {
        // This walks every write route as one user: more than the general per-minute API limit (Phase 14 added many).
        config(['legalworkspace.api.rate_limit_per_minute' => 10000]);
        $this->enforceSubscriptions();
        $advocate = $this->practiceOwner();
        $this->trial($advocate, now()->subDay());
        $headers = $this->bearer($advocate);

        $uuid = '00000000-0000-4000-8000-000000000000';
        $allowed = [
            'api.v1.chambers.leave', 'api.v1.chamber-invitations.reject',
            // Phase 13: declining or ending something that involves another advocate.
            'api.v1.network.connections.reject', 'api.v1.network.connections.destroy', 'api.v1.referrals.reject', 'api.v1.referrals.withdraw',
            // Phase 14: reading, privacy and safety in chat.
            'api.v1.chat.conversations.read', 'api.v1.chat.conversations.delivered', 'api.v1.chat.conversations.typing',
            'api.v1.chat.conversations.settings', 'api.v1.chat.heartbeat', 'api.v1.chat.settings.update', 'api.v1.chat.blocks.store',
            'api.v1.chat.blocks.destroy', 'api.v1.chat.groups.leave', 'api.v1.chat.invitations.answer', 'api.v1.reports.store',
        ];
        $checked = 0;

        foreach (Route::getRoutes() as $route) {
            if (! in_array('subscription', $route->gatherMiddleware(), true)) {
                continue;
            }
            foreach (array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) as $method) {
                $uri = '/'.preg_replace('/\{role\}/', 'advocate', preg_replace('/\{(?!role\})[a-z_]+\}/', $uuid, $route->uri()));
                $response = $this->withHeaders($headers)->json($method, $uri, []);

                if (in_array($route->getName(), $allowed, true)) {
                    $this->assertNotSame(402, $response->getStatusCode(), "{$method} {$uri}");
                } else {
                    $this->assertSame(402, $response->getStatusCode(), "{$method} {$uri} must be refused in read-only mode");
                    $this->assertSame('subscription_read_only', $response->json('code'), "{$method} {$uri}");
                }
                $checked++;
            }
        }

        // The advocate and AI groups together have well over fifty write endpoints.
        $this->assertGreaterThan(50, $checked);
    }

    public function test_grace_period_keeps_full_access_then_the_account_becomes_read_only(): void
    {
        $this->enforceSubscriptions(graceDays: 3);
        $advocate = $this->practiceOwner();
        $this->subscribe($advocate, null, now()->subDay());

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/subscription')
            ->assertJsonPath('data.access.status', 'grace')
            ->assertJsonPath('data.access.mode', 'full')
            ->assertJsonPath('data.access.days_left', 2)
            ->assertJsonPath('data.access.renewal_due', true);
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/clients', $this->newClient())->assertCreated();

        Carbon::setTestNow(now()->addDays(3));
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/subscription')
            ->assertJsonPath('data.access.status', 'expired')->assertJsonPath('data.access.mode', 'read_only');
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/clients', [...$this->newClient(), 'phone' => '+919811100002'])
            ->assertStatus(402)->assertJsonPath('code', 'subscription_read_only');
    }

    public function test_grace_days_are_configurable_by_the_super_admin(): void
    {
        $this->enforceSubscriptions(graceDays: 3);
        $advocate = $this->practiceOwner();
        $this->subscribe($advocate, null, now()->subDays(2));

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')->assertJsonPath('data.subscription.status', 'grace');

        $this->withHeaders($this->bearer($this->superAdmin()))->putJson('/api/v1/admin/billing/settings', [
            'enforcement_enabled' => true, 'trial_enabled' => true, 'trial_days' => 14, 'grace_days' => 1, 'reminder_days' => [7, 3, 1],
        ])->assertOk()->assertJsonPath('data.grace_days', 1);

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')
            ->assertJsonPath('data.subscription.status', 'expired')->assertJsonPath('data.subscription.mode', 'read_only');
    }

    public function test_clients_and_the_super_admin_have_no_subscription_and_are_not_restricted(): void
    {
        $advocate = $this->practiceOwner();
        [$client, $clientUser] = $this->portalClient($advocate);
        $case = $this->caseOf($advocate, [$client]);

        $this->enforceSubscriptions(trial: false);

        $this->withHeaders($this->bearer($clientUser))->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.subscription', null);
        $this->withHeaders($this->bearer($clientUser))->getJson('/api/v1/my/cases')->assertOk()->assertJsonPath('data.items.0.uuid', $case->uuid);
        $this->withHeaders($this->bearer($this->superAdmin()))->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.subscription', null);
        $this->assertSame(0, Subscription::query()->count());
    }

    public function test_chamber_permissions_still_apply_and_read_only_follows_the_member_not_the_chamber(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $junior = $this->joinChamber($chamber, MembershipRole::JuniorAdvocate);

        $this->enforceSubscriptions();
        $this->subscribe($owner);
        $this->subscribe($junior);

        // A valid subscription never grants a chamber permission the member does not have.
        $this->assertNotContains(ChamberPermission::ManageMembers->value, config('legalworkspace.chambers.role_permissions.junior_advocate', []));
        $this->withHeaders($this->bearer($junior))->postJson("/api/v1/chambers/{$chamber->uuid}/invitations", ['contact' => '+919811100009', 'role' => 'advocate'])
            ->assertStatus(403)->assertJsonPath('code', 'permission_denied');

        // A member whose own subscription ended is read-only in the chamber too; the owner is not affected.
        $this->subscribe($junior, null, now()->subDays(10));
        $this->withHeaders($this->inPractice($junior, $chamber))->postJson('/api/v1/clients', $this->newClient())
            ->assertStatus(402)->assertJsonPath('code', 'subscription_read_only');
        $this->withHeaders($this->inPractice($owner, $chamber))->postJson('/api/v1/clients', $this->newClient())->assertCreated();
    }

    public function test_premium_features_follow_the_plan(): void
    {
        $this->enforceSubscriptions();
        $this->useMockAi();
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        $this->subscribe($advocate, $this->billingPlan(['features' => []]));
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => 'Hello'])
            ->assertStatus(402)->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('meta.feature', 'ai_assistant');
        $this->withHeaders($headers)->postJson('/api/v1/chambers', ['name' => 'Verma Chambers'])
            ->assertStatus(402)->assertJsonPath('meta.feature', 'chambers');
        // Core work is part of every plan.
        $this->withHeaders($headers)->postJson('/api/v1/clients', $this->newClient())->assertCreated();

        // The assistant without case and document AI.
        $this->subscribe($advocate, $this->billingPlan(['features' => [PlanFeature::AiAssistant->value]]));
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['content' => 'Hello'])->assertCreated();
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['content' => 'Summarise', 'kind' => 'case', 'case' => $case->uuid])
            ->assertStatus(402)->assertJsonPath('meta.feature', 'legal_ai');

        // During the trial every premium feature is available.
        $other = $this->practiceOwner();
        $this->withHeaders($this->bearer($other))->postJson('/api/v1/chambers', ['name' => 'Trial Chambers'])->assertCreated();
    }

    public function test_plan_limits_refuse_new_records_and_cap_ai_requests(): void
    {
        $this->enforceSubscriptions();
        $advocate = $this->practiceOwner();
        $this->clientOf($advocate);
        $this->subscribe($advocate, $this->billingPlan(['limits' => ['clients' => 1, 'active_cases' => 1, 'ai_daily_requests' => 5]]));
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson('/api/v1/clients', $this->newClient())
            ->assertStatus(402)->assertJsonPath('code', 'plan_limit_reached')
            ->assertJsonPath('meta.limit', 'clients')->assertJsonPath('meta.allowed', 1)->assertJsonPath('meta.used', 1);
        $this->assertSame(1, Client::query()->count());

        $this->withHeaders($headers)->getJson('/api/v1/ai/status')->assertOk()
            ->assertJsonPath('data.usage.daily.request_limit', 5);

        // A plan without limits removes the cap.
        $this->subscribe($advocate, $this->billingPlan());
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/clients', $this->newClient())->assertCreated();
    }

    public function test_hearing_reminders_continue_for_a_read_only_advocate(): void
    {
        $this->freezeNow('2026-12-08 10:00');
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        $uuid = $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-20', 'hearing_time' => '10:30']);

        // The subscription ends before the first reminder is due.
        $this->enforceSubscriptions(trial: false);
        $this->subscribe($advocate, null, now()->subDays(10));
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')->assertJsonPath('data.subscription.mode', 'read_only');

        $this->freezeNow('2026-12-16 09:05');
        $this->artisan('legalworkspace:send-hearing-reminders')->assertSuccessful();

        $hearingId = Hearing::query()->where('uuid', $uuid)->value('id');
        $this->assertGreaterThan(0, NotificationDelivery::query()
            ->where('user_id', $advocate->id)->where('category', 'hearing_reminders')
            ->whereHas('reminder', fn ($q) => $q->where('hearing_id', $hearingId))->count());
        $this->assertNotNull(Hearing::query()->find($hearingId));
    }

    public function test_only_advocates_reach_the_billing_endpoints(): void
    {
        $advocate = $this->practiceOwner();
        [, $clientUser] = $this->portalClient($advocate);

        $this->getJson('/api/v1/billing/subscription')->assertStatus(401);
        $this->withHeaders($this->bearer($clientUser))->getJson('/api/v1/billing/subscription')->assertStatus(403);
        $this->withHeaders($this->bearer($clientUser))->get('/api/v1/billing/export')->assertStatus(403);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/admin/billing/overview')->assertStatus(403);
        $this->withHeaders($this->bearer($this->makeUser(PlatformRole::Client)))->getJson('/api/v1/admin/billing/subscribers')->assertStatus(403);
    }
}
