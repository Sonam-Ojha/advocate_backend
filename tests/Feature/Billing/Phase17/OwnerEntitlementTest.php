<?php

namespace Tests\Feature\Billing\Phase17;

use App\Enums\AdminLevel;
use App\Models\AdminAuditLog;
use App\Models\BillingAudit;
use App\Models\ComplimentaryAccess;
use App\Models\PlatformAdmin;
use App\Models\User;
use App\Services\Admin\AdminAccess;
use App\Services\Billing\SubscriptionAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Owner decision 2026-12-13 (KNOWN_ISSUES #184): no admin, the Owner Admin included, grants access to their own account in
 * the console. An Owner Admin who also practises gets a system entitlement from the server command only, audited.
 */
class OwnerEntitlementTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, HearingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    /** An advocate who is the Owner Admin (ownership moved to their invited admin row). */
    private function ownerAdvocate(): User
    {
        $this->ownerAdmin();
        $advocate = $this->practiceOwner();
        $this->adminWith(['billing.view'], $advocate);
        PlatformAdmin::query()->where('owner_slot', 1)->update(['owner_slot' => null, 'level' => AdminLevel::Admin->value]);
        app(AdminAccess::class)->rowOf($advocate)->forceFill(['level' => AdminLevel::Owner, 'owner_slot' => 1, 'admin_role_id' => null])->save();
        app(AdminAccess::class)->forget();

        return $advocate;
    }

    public function test_the_server_grants_changes_and_revokes_the_owners_system_entitlement_with_audit(): void
    {
        $owner = $this->ownerAdvocate();
        $this->enforceSubscriptions();

        $this->artisan('legalworkspace:owner-entitlement')->expectsOutput('No complimentary access.')->assertSuccessful();
        // Declined: nothing changes.
        $this->artisan('legalworkspace:owner-entitlement', ['action' => 'grant', '--type' => 'lifetime', '--reason' => 'Founder practice'])
            ->expectsConfirmation('Grant the system entitlement?', 'no')->assertFailed();
        $this->assertDatabaseCount('complimentary_accesses', 0);

        $this->artisan('legalworkspace:owner-entitlement', ['action' => 'grant', '--type' => 'lifetime', '--reason' => 'Founder practice'])
            ->expectsConfirmation('Grant the system entitlement?', 'yes')->assertSuccessful();
        $row = ComplimentaryAccess::query()->sole();
        $this->assertTrue($row->system);
        $this->assertNull($row->granted_by);
        $this->assertSame('complimentary', app(SubscriptionAccess::class)->for($owner->fresh(), false)?->status->value);
        $this->assertTrue(BillingAudit::query()->where('type', 'complimentary_granted')->whereNull('actor_id')->get()
            ->contains(fn (BillingAudit $a) => ($a->properties['system'] ?? false) === true));
        $this->assertTrue(AdminAuditLog::query()->where('action', 'billing.owner_entitlement.granted')->whereNull('admin_user_id')
            ->where('reason', '[server] Founder practice')->exists());

        // A second grant is refused; change to temporary, then revoke.
        $this->artisan('legalworkspace:owner-entitlement', ['action' => 'grant', '--type' => 'lifetime', '--reason' => 'Again'])->assertFailed();
        $until = now()->addMonths(6)->toDateString();
        $this->artisan('legalworkspace:owner-entitlement', ['action' => 'change', '--type' => 'temporary', '--until' => $until, '--reason' => 'Six months'])
            ->expectsConfirmation('Change the system entitlement?', 'yes')->assertSuccessful();
        $this->assertNotNull($row->fresh()->expires_at);
        $this->assertTrue(AdminAuditLog::query()->where('action', 'billing.owner_entitlement.changed')->exists());
        $this->artisan('legalworkspace:owner-entitlement', ['action' => 'change', '--type' => 'temporary', '--until' => '2020-01-01', '--reason' => 'Past'])->assertFailed();

        $this->artisan('legalworkspace:owner-entitlement', ['action' => 'revoke', '--reason' => 'Stopped practising'])
            ->expectsConfirmation('Revoke the system entitlement?', 'yes')->assertSuccessful();
        $this->assertNotNull($row->fresh()->revoked_at);
        $this->assertTrue(AdminAuditLog::query()->where('action', 'billing.owner_entitlement.revoked')->exists());
    }

    public function test_the_console_cannot_grant_or_change_it_neither_the_owner_nor_another_admin(): void
    {
        $owner = $this->ownerAdvocate();
        $this->artisan('legalworkspace:owner-entitlement', ['action' => 'grant', '--type' => 'lifetime', '--reason' => 'Founder practice'])
            ->expectsConfirmation('Grant the system entitlement?', 'yes')->assertSuccessful();
        $row = ComplimentaryAccess::query()->sole();

        // The Owner Admin keeps platform management but cannot touch their own access.
        $this->asAdmin($owner);
        $this->patchJson("/api/v1/admin/billing/subscribers/{$owner->uuid}/complimentary", ['type' => 'temporary', 'expires_at' => now()->addDay()->toDateString(), 'reason' => 'Mine'])
            ->assertForbidden()->assertJsonPath('code', 'not_yourself');
        $this->getJson("/api/v1/admin/billing/subscribers/{$owner->uuid}")->assertOk()->assertJsonPath('data.complimentary.0.system', true);

        // Another admin sees it but cannot change, revoke or replace it.
        $other = $this->adminWith(['billing.view', 'complimentary.view', 'complimentary.create', 'complimentary.edit']);
        $this->app['auth']->forgetGuards();
        $this->asAdmin($other);
        $this->patchJson("/api/v1/admin/billing/subscribers/{$owner->uuid}/complimentary", ['type' => 'temporary', 'expires_at' => now()->addDay()->toDateString(), 'reason' => 'Shorter'])
            ->assertUnprocessable()->assertJsonPath('code', 'system_entitlement');
        $this->deleteJson("/api/v1/admin/billing/subscribers/{$owner->uuid}/complimentary", ['reason' => 'Remove'])
            ->assertUnprocessable()->assertJsonPath('code', 'system_entitlement');
        $this->postJson("/api/v1/admin/billing/subscribers/{$owner->uuid}/complimentary", ['type' => 'lifetime', 'reason' => 'Another'])
            ->assertUnprocessable()->assertJsonPath('code', 'complimentary_exists');
        $this->assertNull($row->fresh()->revoked_at);

        // Revoked on the server, it cannot be reactivated from the console either.
        $this->artisan('legalworkspace:owner-entitlement', ['action' => 'revoke', '--reason' => 'Stopped'])
            ->expectsConfirmation('Revoke the system entitlement?', 'yes')->assertSuccessful();
        $this->postJson("/api/v1/admin/billing/subscribers/{$owner->uuid}/complimentary/{$row->uuid}/reactivate", ['reason' => 'Back'])
            ->assertUnprocessable()->assertJsonPath('code', 'system_entitlement');
    }

    public function test_an_owner_without_an_advocate_account_has_nothing_to_set(): void
    {
        $this->ownerAdmin();
        $this->artisan('legalworkspace:owner-entitlement', ['action' => 'grant', '--type' => 'lifetime', '--reason' => 'Free'])
            ->expectsOutputToContain('no advocate account')->assertFailed();
        $this->assertDatabaseCount('complimentary_accesses', 0);
    }
}
