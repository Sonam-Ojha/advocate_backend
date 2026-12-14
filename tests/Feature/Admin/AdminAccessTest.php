<?php

namespace Tests\Feature\Admin;

use App\Enums\AdminLevel;
use App\Enums\AdminStatus;
use App\Enums\PlatformRole;
use App\Models\AdminAuditLog;
use App\Models\AdminRole;
use App\Models\PlatformAdmin;
use App\Services\Admin\AdminAccess;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\AdminRoles;
use App\Services\Admin\TwoFactor\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 16 foundation: admin access, owner protection, escalation, re-authentication, admin session, audit log. */
class AdminAccessTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_the_first_bootstrap_super_admin_becomes_the_owner_and_later_ones_super_admins(): void
    {
        $first = $this->makeUser(PlatformRole::SuperAdmin);
        $second = $this->makeUser(PlatformRole::SuperAdmin);

        $this->asAdmin($first)->getJson('/api/v1/admin/session')->assertOk()
            ->assertJsonPath('data.level', 'owner')->assertJsonPath('data.role', null);
        $this->asAdmin($second)->getJson('/api/v1/admin/session')->assertOk()
            ->assertJsonPath('data.level', 'admin')->assertJsonPath('data.role', 'super_admin');

        $this->assertSame(1, PlatformAdmin::query()->where('owner_slot', 1)->count());
    }

    public function test_the_console_refuses_tokens_people_without_access_and_missing_permissions(): void
    {
        $advocate = $this->makeUser(PlatformRole::Advocate);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/admin/session')
            ->assertForbidden()->assertJsonPath('code', 'admin_web_only');
        $this->asAdmin($advocate)->getJson('/api/v1/admin/session')
            ->assertForbidden()->assertJsonPath('code', 'admin_access_required');

        $support = $this->adminWith('support_admin');
        $this->asAdmin($support)->getJson('/api/v1/admin/roles')
            ->assertForbidden()->assertJsonPath('code', 'permission_denied')->assertJsonPath('meta.permission', 'roles.view');
        $this->asAdmin($support)->getJson('/api/v1/admin/moderation')->assertForbidden();
    }

    public function test_an_advocate_admin_needs_the_admin_sign_in_and_never_gets_admin_through_a_token(): void
    {
        $password = $this->strongPassword();
        $advocate = $this->makeUser(PlatformRole::Advocate, ['email' => 'adv-admin@example.test', 'password' => $password]);
        $this->adminWith(['dashboard.view', 'audit.view'], $advocate);

        // Ordinary web session: no admin flag yet.
        $this->asAdmin($advocate, adminSession: false)->getJson('/api/v1/admin/audit')
            ->assertForbidden()->assertJsonPath('code', 'admin_session_required');
        // Mobile token: never.
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/admin/audit')
            ->assertForbidden()->assertJsonPath('code', 'admin_web_only');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.admin', null);

        // The admin sign-in checks the password; since Phase 19 the flag is set only after the two-factor code. The advocate
        // keeps their role.
        $this->bearer($advocate);
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->fromWeb()->postJson('/api/v1/auth/admin/login', ['email' => 'adv-admin@example.test', 'password' => $password])->assertOk()
            ->assertJsonPath('data.two_factor', 'setup')
            ->assertJsonPath('data.user.admin.session_active', false)->assertJsonPath('data.user.admin.permissions', ['dashboard.view', 'audit.view']);
        $this->fromWeb()->getJson('/api/v1/admin/audit')->assertForbidden()->assertJsonPath('code', 'two_factor_setup_required');
        $secret = $this->fromWeb()->postJson('/api/v1/admin/two-factor/setup')->assertOk()->json('data.secret');
        $this->fromWeb()->postJson('/api/v1/admin/two-factor/confirm', ['code' => app(Totp::class)->code($secret, app(Totp::class)->step())])
            ->assertOk()->assertJsonCount(10, 'data.recovery_codes')->assertJsonPath('data.user.admin.session_active', true);
        $modules = $this->fromWeb()->getJson('/api/v1/admin/audit')->assertOk()->json('data.modules');
        $this->assertSame(array_values(array_unique($modules)), $modules, 'each module once (list keys in the website)');
        $this->fromWeb()->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.admin.session_active', true)->assertJsonPath('data.roles', ['advocate']);
        $this->assertTrue(AdminAuditLog::query()->where('action', 'admin.sign_in')->exists());

        // The flag expires after the idle time; leaving the console keeps the ordinary session.
        $this->travel((int) config('legalworkspace.admin.session_idle_minutes') + 1)->minutes();
        $this->fromWeb()->getJson('/api/v1/admin/audit')->assertForbidden()->assertJsonPath('code', 'admin_session_required');
        $this->fromWeb()->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_suspended_and_revoked_admins_lose_access_and_cannot_use_the_admin_sign_in(): void
    {
        $password = $this->strongPassword();
        $owner = $this->ownerAdmin();
        $other = $this->adminWith('support_admin', $this->makeUser(PlatformRole::SuperAdmin, ['email' => 'helper@example.test', 'password' => $password]));
        $row = PlatformAdmin::query()->where('user_id', $other->id)->firstOrFail();

        $this->asAdmin($owner)->postJson("/api/v1/admin/admins/{$row->uuid}/status", ['status' => 'suspended', 'reason' => 'On leave'])
            ->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->asAdmin($other)->getJson('/api/v1/admin/session')->assertForbidden()->assertJsonPath('code', 'admin_access_required');

        $this->bearer($owner);
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->fromWeb()->postJson('/api/v1/auth/admin/login', ['email' => 'helper@example.test', 'password' => $password])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_the_owner_is_protected_and_nobody_changes_their_own_access(): void
    {
        $owner = $this->ownerAdmin();
        $super = $this->adminWith('super_admin');
        $ownerRow = PlatformAdmin::query()->where('user_id', $owner->id)->firstOrFail();
        $superRow = PlatformAdmin::query()->where('user_id', $super->id)->firstOrFail();
        $support = app(AdminRoles::class)->preset('support_admin');

        $this->asAdmin($super)->postJson("/api/v1/admin/admins/{$ownerRow->uuid}/status", ['status' => 'suspended', 'reason' => 'Takeover'])
            ->assertForbidden()->assertJsonPath('code', 'owner_protected');
        $this->asAdmin($super)->patchJson("/api/v1/admin/admins/{$ownerRow->uuid}/role", ['role' => $support->uuid])
            ->assertForbidden()->assertJsonPath('code', 'owner_protected');
        $this->asAdmin($super)->postJson("/api/v1/admin/admins/{$superRow->uuid}/status", ['status' => 'revoked', 'reason' => 'Myself'])
            ->assertForbidden()->assertJsonPath('code', 'not_yourself');
        $this->asAdmin($super)->postJson("/api/v1/admin/admins/{$superRow->uuid}/transfer-ownership", ['reason' => 'Mine now'])
            ->assertForbidden()->assertJsonPath('code', 'owner_only');
        $this->assertSame(AdminLevel::Owner, $ownerRow->fresh()->level);
    }

    public function test_the_owner_transfers_ownership_and_keeps_full_access(): void
    {
        $owner = $this->ownerAdmin();
        $super = $this->adminWith('super_admin');
        $superRow = PlatformAdmin::query()->where('user_id', $super->id)->firstOrFail();

        $this->asAdmin($owner, reauth: false)->postJson("/api/v1/admin/admins/{$superRow->uuid}/transfer-ownership", ['reason' => 'Handover'])
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($owner)->postJson("/api/v1/admin/admins/{$superRow->uuid}/transfer-ownership", ['reason' => 'Handover'])->assertOk();

        $this->assertTrue($superRow->fresh()->isOwner());
        $former = PlatformAdmin::query()->where('user_id', $owner->id)->firstOrFail();
        $this->assertSame(AdminLevel::Admin, $former->level);
        $this->assertSame('super_admin', $former->role?->key);
        $this->assertSame(1, PlatformAdmin::query()->where('owner_slot', 1)->count());
    }

    public function test_no_admin_can_grant_or_assign_a_permission_they_do_not_hold(): void
    {
        $this->ownerAdmin();
        $limited = $this->adminWith(['dashboard.view', 'roles.view', 'roles.edit', 'admins.view', 'admins.edit', 'support.view']);
        $target = $this->adminWith(['dashboard.view', 'support.view']);
        $targetRow = PlatformAdmin::query()->where('user_id', $target->id)->firstOrFail();
        $superRole = app(AdminRoles::class)->preset('super_admin');

        $this->asAdmin($limited)->postJson('/api/v1/admin/roles', ['name' => 'Escalate', 'permissions' => ['support.view', 'billing.edit']])
            ->assertForbidden()->assertJsonPath('code', 'permission_not_held');
        $this->asAdmin($limited)->patchJson("/api/v1/admin/roles/{$superRole->uuid}", ['permissions' => ['dashboard.view']])
            ->assertForbidden()->assertJsonPath('code', 'permission_not_held');
        $this->asAdmin($limited)->patchJson("/api/v1/admin/admins/{$targetRow->uuid}/role", ['role' => $superRole->uuid])
            ->assertForbidden()->assertJsonPath('code', 'permission_not_held');

        $made = $this->asAdmin($limited)->postJson('/api/v1/admin/roles', ['name' => 'Helpdesk', 'permissions' => ['support.view', 'dashboard.view']])
            ->assertCreated()->json('data');
        $this->assertSame(['dashboard.view', 'support.view'], $made['permissions']);
        $this->assertSame(['dashboard.view', 'support.view'], AdminRole::query()->where('uuid', $made['uuid'])->first()->permissionList());
    }

    public function test_sensitive_actions_need_a_recent_password_and_wrong_passwords_are_refused_and_audited(): void
    {
        $password = $this->strongPassword();
        $owner = $this->makeUser(PlatformRole::SuperAdmin, ['password' => $password]);

        $this->asAdmin($owner, reauth: false)->postJson('/api/v1/admin/roles', ['name' => 'Ops', 'permissions' => ['dashboard.view']])
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->postJson('/api/v1/admin/session/reauth', ['password' => 'not-the-password'])
            ->assertUnprocessable()->assertJsonPath('code', 'reauth_failed');
        $this->postJson('/api/v1/admin/session/reauth', ['password' => $password])->assertOk();
        $this->postJson('/api/v1/admin/roles', ['name' => 'Ops', 'permissions' => ['dashboard.view']])->assertCreated();

        $this->travel((int) config('legalworkspace.admin.reauth_minutes') + 1)->minutes();
        $this->getJson('/api/v1/admin/session')->assertOk()->assertJsonPath('data.reauth_fresh', false);

        $this->assertSame(1, AdminAuditLog::query()->where('action', 'admin.reauth')->where('result', 'refused')->count());
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'roles.create')->count());
        foreach (AdminAuditLog::query()->get() as $entry) {
            $this->assertStringNotContainsString($password, json_encode($entry->toArray()));
        }
    }

    public function test_the_audit_log_is_append_only_drops_secrets_and_is_searchable_and_exportable(): void
    {
        $owner = $this->ownerAdmin();
        $this->asAdmin($owner)->getJson('/api/v1/admin/session')->assertOk();
        $entry = app(AdminAudit::class)->record('features.update', 'features', ['type' => 'feature', 'uuid' => null],
            ['enabled' => true], ['enabled' => false, 'api_key' => 'sk-should-not-be-stored', 'password' => 'nope'], 'Maintenance', actor: $owner);

        $this->assertSame(['enabled' => false], $entry->changes['after']);
        $this->assertThrows(fn () => $entry->forceFill(['reason' => 'changed'])->save(), LogicException::class);
        $this->assertThrows(fn () => $entry->delete(), LogicException::class);

        $this->getJson('/api/v1/admin/audit?module=features')->assertOk()
            ->assertJsonPath('data.pagination.total', 1)->assertJsonPath('data.items.0.reason', 'Maintenance');
        $csv = $this->get('/api/v1/admin/audit/export?module=features')->assertOk()->streamedContent();
        $this->assertStringContainsString('features.update', $csv);
        $this->assertStringNotContainsString('sk-should-not-be-stored', $csv);
        $this->assertTrue(AdminAuditLog::query()->where('action', 'audit.export')->exists());
    }

    public function test_every_admin_write_is_audited_even_without_a_service_entry(): void
    {
        $owner = $this->ownerAdmin();
        $this->asAdmin($owner)->putJson('/api/v1/admin/moderation/guidelines', ['guidelines_en' => 'Be kind.', 'guidelines_hi' => 'विनम्र रहें।'])->assertOk();

        $this->assertTrue(AdminAuditLog::query()->where('module', 'moderation')->exists());
    }

    public function test_existing_advocates_are_invited_and_answer_in_their_own_session(): void
    {
        $owner = $this->ownerAdmin();
        $advocate = $this->makeUser(PlatformRole::Advocate, ['email' => 'invitee@example.test', 'password' => $this->strongPassword()]);
        $client = $this->makeUser(PlatformRole::Client, ['email' => 'client@example.test']);
        $unverified = $this->makeUser(PlatformRole::Advocate, ['email' => 'unverified@example.test', 'email_verified_at' => null]);
        $role = app(AdminRoles::class)->preset('verification_admin');

        foreach (['client@example.test', 'unverified@example.test', 'nobody@example.test'] as $email) {
            $this->asAdmin($owner)->postJson('/api/v1/admin/admins/invitations', ['email' => $email, 'role' => $role->uuid])
                ->assertUnprocessable()->assertJsonPath('code', 'invite_advocates_only');
        }
        $uuid = $this->asAdmin($owner)->postJson('/api/v1/admin/admins/invitations', ['email' => 'invitee@example.test', 'role' => $role->uuid])
            ->assertCreated()->json('data.uuid');

        // Someone else cannot answer it.
        $this->withHeaders($this->bearer($client))->postJson("/api/v1/account/admin-invitations/{$uuid}/accept")->assertNotFound();

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/account/admin-invitations')->assertOk()
            ->assertJsonPath('data.items.0.uuid', $uuid)->assertJsonPath('data.items.0.invited_by', $owner->name);
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/account/admin-invitations/{$uuid}/accept")->assertOk();

        app(AdminAccess::class)->forget();
        $this->assertTrue(app(AdminAccess::class)->can($advocate, 'verification.approve'));
        $this->assertFalse(app(AdminAccess::class)->can($advocate, 'billing.view'));
        $this->assertTrue($advocate->fresh()->hasRole(PlatformRole::Advocate->value));
        $this->assertFalse($unverified->fresh()->platformAdmin()->exists());
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $advocate->id]);
    }

    public function test_a_console_only_account_can_be_created_and_roles_in_use_cannot_be_deleted(): void
    {
        $owner = $this->ownerAdmin();
        $role = $this->asAdmin($owner)->postJson('/api/v1/admin/roles', ['name' => 'Night shift', 'permissions' => ['dashboard.view', 'support.view']])
            ->assertCreated()->json('data');

        $created = $this->postJson('/api/v1/admin/admins', ['name' => 'Night Operator', 'email' => 'night@example.test', 'role' => $role['uuid']])
            ->assertCreated()->json('data');
        $this->assertSame('active', $created['status']);
        $this->assertSame(AdminStatus::Active, PlatformAdmin::query()->where('uuid', $created['uuid'])->first()->status);

        $this->deleteJson("/api/v1/admin/roles/{$role['uuid']}")->assertUnprocessable()->assertJsonPath('code', 'role_in_use');
        $preset = app(AdminRoles::class)->preset('support_admin');
        $this->deleteJson("/api/v1/admin/roles/{$preset->uuid}")->assertUnprocessable()->assertJsonPath('code', 'preset_role');
    }

    public function test_the_transfer_owner_command_moves_ownership_to_an_active_admin_only(): void
    {
        $owner = $this->ownerAdmin();
        $next = $this->adminWith('support_admin', $this->makeUser(PlatformRole::SuperAdmin, ['email' => 'next-owner@example.test']));
        $this->makeUser(PlatformRole::Advocate, ['email' => 'plain@example.test']);

        $this->artisan('legalworkspace:transfer-owner', ['--email' => 'plain@example.test', '--reason' => 'Test'])->assertFailed();
        $this->artisan('legalworkspace:transfer-owner', ['--email' => 'next-owner@example.test', '--reason' => 'Owner left'])
            ->expectsConfirmation('Transfer ownership?', 'yes')->assertSuccessful();

        $this->assertTrue(PlatformAdmin::query()->where('user_id', $next->id)->first()->isOwner());
        $this->assertFalse(PlatformAdmin::query()->where('user_id', $owner->id)->first()->isOwner());
        $this->assertTrue(AdminAuditLog::query()->where('action', 'admins.ownership_transferred')->where('reason', '[console] Owner left')->exists());
    }

    public function test_a_refused_admin_request_is_recorded_without_its_data(): void
    {
        $limited = $this->adminWith(['dashboard.view']);
        $this->asAdmin($limited)->postJson('/api/v1/admin/roles', ['name' => 'Sneaky', 'permissions' => ['audit.view']])
            ->assertForbidden()->assertJsonPath('code', 'permission_denied');

        $entry = AdminAuditLog::query()->where('result', 'refused')->latest('id')->first();
        $this->assertNotNull($entry);
        $this->assertSame('api.v1.admin.roles.store', $entry->action);
        $this->assertSame('roles', $entry->module);
        $this->assertSame(['before' => null, 'after' => ['permission' => 'roles.edit']], $entry->changes);
        $this->assertStringNotContainsString('Sneaky', json_encode($entry->toArray()));
    }
}
