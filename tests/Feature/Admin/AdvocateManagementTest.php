<?php

namespace Tests\Feature\Admin;

use App\Enums\PlatformRole;
use App\Enums\RestrictionKind;
use App\Enums\UserStatus;
use App\Models\AdminAuditLog;
use App\Models\AuthEvent;
use App\Models\UserRestriction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PeopleTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 16 group A: advocate management (list, detail, suspend / restore / restrict / sign out, notes, bulk, export). */
class AdvocateManagementTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, PeopleTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_the_list_searches_and_filters_and_never_shows_practice_data(): void
    {
        $owner = $this->ownerAdmin();
        $verified = $this->advocateWithPractice(['name' => 'Asha Verma'], ['enrollment_number' => 'D/4242/2015', 'verification_status' => 'verified']);
        $suspended = $this->advocateWithPractice(['name' => 'Vikram Rao']);
        $suspended->forceFill(['status' => UserStatus::Suspended])->save();

        $list = $this->asAdmin($owner)->getJson('/api/v1/admin/advocates')->assertOk();
        $this->assertSame(2, $list->json('data.pagination.total'));
        $this->assertStringNotContainsString(self::CLIENT_RECORD_NAME, $list->getContent());
        $this->assertStringNotContainsString(self::CASE_TITLE, $list->getContent());
        $this->assertStringNotContainsString('"id"', $list->getContent());
        $row = collect($list->json('data.items'))->firstWhere('uuid', $verified->uuid);
        $this->assertSame(1, $row['cases']);
        $this->assertSame(1, $row['clients']);
        $this->assertSame('none', $row['access_status']);
        $this->assertFalse($row['has_admin_access']);
        // The verification tabs' counts: one verified and one unverified (suspended) advocate.
        $list->assertJsonPath('data.verification_counts', ['all' => 2, 'unverified' => 1, 'pending' => 0, 'verified' => 1]);
        $this->getJson('/api/v1/admin/advocates?status=suspended&verification=verified')->assertJsonPath('data.pagination.total', 0)
            ->assertJsonPath('data.verification_counts', ['all' => 1, 'unverified' => 1, 'pending' => 0, 'verified' => 0]);

        $this->getJson('/api/v1/admin/advocates?search=4242')->assertOk()
            ->assertJsonPath('data.pagination.total', 1)->assertJsonPath('data.items.0.uuid', $verified->uuid);
        $this->getJson('/api/v1/admin/advocates?search='.urlencode($suspended->email))->assertJsonPath('data.items.0.uuid', $suspended->uuid);
        $this->getJson('/api/v1/admin/advocates?status=suspended')->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.uuid', $suspended->uuid);
        $this->getJson('/api/v1/admin/advocates?verification=verified')->assertJsonPath('data.pagination.total', 1);
        $this->getJson('/api/v1/admin/advocates?verification=unverified')->assertJsonPath('data.items.0.uuid', $suspended->uuid);
        $this->getJson('/api/v1/admin/advocates?access=none')->assertJsonPath('data.pagination.total', 2);
        $this->getJson('/api/v1/admin/advocates?access=trial')->assertJsonPath('data.pagination.total', 0);
        $this->getJson('/api/v1/admin/advocates?search=%25')->assertJsonPath('data.pagination.total', 0);
        $this->getJson('/api/v1/admin/advocates?status=bogus')->assertUnprocessable();
    }

    public function test_the_list_does_not_grow_queries_with_the_number_of_rows(): void
    {
        $owner = $this->ownerAdmin();
        $this->advocateWithPractice();
        $count = function () use ($owner) {
            $this->asAdmin($owner);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/admin/advocates')->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $few = $count();
        foreach (range(1, 4) as $i) {
            $this->advocateWithPractice();
        }
        $this->assertSame($few, $count());
    }

    public function test_the_detail_shows_counts_subscription_and_sign_in_metadata_only(): void
    {
        $owner = $this->ownerAdmin();
        $advocate = $this->advocateWithPractice();
        AuthEvent::query()->create([
            'type' => 'login_succeeded', 'user_id' => $advocate->id, 'method' => 'password', 'channel' => 'web', 'portal' => 'advocate',
            'ip_address' => '203.0.113.77', 'user_agent' => 'SecretBrowser/1.0', 'identifier_hash' => str_repeat('a', 64), 'occurred_at' => now(),
        ]);

        $response = $this->asAdmin($owner)->getJson("/api/v1/admin/advocates/{$advocate->uuid}")->assertOk()
            ->assertJsonPath('data.account.uuid', $advocate->uuid)
            ->assertJsonPath('data.counts.cases', 1)
            ->assertJsonPath('data.counts.clients', 1)
            ->assertJsonPath('data.counts.chambers', 0)
            ->assertJsonPath('data.verification.method', 'manual')
            ->assertJsonPath('data.subscription.access.status', 'none')
            ->assertJsonPath('data.sign_in_events.0.method', 'password')
            ->assertJsonPath('data.moderation.open_reports', 0);
        foreach ([self::CLIENT_RECORD_NAME, self::CASE_TITLE, '203.0.113.77', 'SecretBrowser', str_repeat('a', 64)] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent());
        }
        $this->assertSame(1, $this->auditCount('advocates.viewed', $advocate->uuid));

        // A client account is not an advocate (and an unknown uuid is a 404).
        $client = $this->clientAccount();
        $this->getJson("/api/v1/admin/advocates/{$client->uuid}")->assertNotFound();
        $this->getJson('/api/v1/admin/advocates/'.fake()->uuid())->assertNotFound();
    }

    public function test_permissions_tokens_and_re_authentication_are_enforced(): void
    {
        $advocate = $this->advocateWithPractice();
        $viewer = $this->adminWith(['advocates.view']);
        $this->asAdmin($viewer)->getJson('/api/v1/admin/advocates')->assertOk();
        $this->postJson("/api/v1/admin/advocates/{$advocate->uuid}/suspend", ['reason' => 'Spam reports'])
            ->assertForbidden()->assertJsonPath('code', 'permission_denied')->assertJsonPath('meta.permission', 'advocates.suspend');
        $this->getJson('/api/v1/admin/advocates/export')->assertForbidden()->assertJsonPath('meta.permission', 'advocates.export');

        $nobody = $this->adminWith(['dashboard.view']);
        $this->asAdmin($nobody)->getJson('/api/v1/admin/advocates')->assertForbidden()->assertJsonPath('code', 'permission_denied');

        // A token is never accepted for the console, even for an advocate who holds admin access.
        $advocateAdmin = $this->adminWith('super_admin', $this->makeUser(PlatformRole::Advocate));
        $this->withHeaders($this->bearer($advocateAdmin))->getJson('/api/v1/admin/advocates')
            ->assertForbidden()->assertJsonPath('code', 'admin_web_only');

        $suspender = $this->adminWith(['advocates.view', 'advocates.suspend']);
        $this->asAdmin($suspender, reauth: false)->postJson("/api/v1/admin/advocates/{$advocate->uuid}/suspend", ['reason' => 'Spam reports'])
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->assertSame(UserStatus::Active, $advocate->fresh()->status);
    }

    public function test_suspend_signs_the_advocate_out_and_restore_brings_them_back(): void
    {
        $owner = $this->ownerAdmin();
        $advocate = $this->advocateWithPractice();
        $token = $this->bearer($advocate);
        $this->withHeaders($token)->getJson('/api/v1/auth/me')->assertOk();

        $this->asAdmin($owner)->postJson("/api/v1/admin/advocates/{$advocate->uuid}/suspend", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/admin/advocates/{$advocate->uuid}/suspend", ['reason' => 'Repeated spam'])->assertOk()
            ->assertJsonPath('data.status', 'suspended');
        $this->assertSame(UserStatus::Suspended, $advocate->fresh()->status);
        $this->assertSame(0, $advocate->tokens()->count());
        $entry = AdminAuditLog::query()->where('action', 'advocates.suspend')->firstOrFail();
        $this->assertSame('Repeated spam', $entry->reason);
        $this->assertSame($advocate->uuid, $entry->target_uuid);
        $this->assertSame(['before' => ['status' => 'active'], 'after' => ['status' => 'suspended']], $entry->changes);
        $this->assertTrue($this->notified($advocate, 'account_status.suspended'));
        $this->postJson("/api/v1/admin/advocates/{$advocate->uuid}/suspend", ['reason' => 'Again'])->assertStatus(409);

        // The old token no longer works and the account cannot sign in.
        $this->app['auth']->forgetGuards();
        $this->withHeaders($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->passwordLogin($advocate)->assertForbidden()->assertJsonPath('code', 'account_inactive');

        $this->asAdmin($owner)->postJson("/api/v1/admin/advocates/{$advocate->uuid}/restore", ['reason' => 'Appeal accepted'])->assertOk()
            ->assertJsonPath('data.status', 'active');
        $this->assertSame(1, $this->auditCount('advocates.restore', $advocate->uuid));
        $this->assertTrue($this->notified($advocate, 'account_status.restored'));
        $this->passwordLogin($advocate)->assertOk();
    }

    public function test_restore_leaves_a_moderation_suspension_to_moderation(): void
    {
        $owner = $this->ownerAdmin();
        $advocate = $this->advocateWithPractice();
        UserRestriction::query()->create(['user_id' => $advocate->id, 'kind' => RestrictionKind::Suspension, 'reason' => 'Mod', 'starts_at' => now()->subMinute(),
            'ends_at' => now()->addDays(3), 'created_by' => $owner->id]);
        $advocate->forceFill(['status' => UserStatus::Suspended])->save();

        $this->asAdmin($owner)->postJson("/api/v1/admin/advocates/{$advocate->uuid}/restore", ['reason' => 'Try'])
            ->assertStatus(409)->assertJsonPath('code', 'moderation_suspension_active');
    }

    public function test_accounts_with_admin_access_are_managed_in_the_admins_module(): void
    {
        $owner = $this->ownerAdmin();
        $advocateAdmin = $this->adminWith(['dashboard.view'], $this->advocateWithPractice());

        $this->asAdmin($owner)->postJson("/api/v1/admin/advocates/{$advocateAdmin->uuid}/suspend", ['reason' => 'Nope'])
            ->assertForbidden()->assertJsonPath('code', 'target_is_admin');
        $this->postJson("/api/v1/admin/advocates/{$advocateAdmin->uuid}/revoke-sessions", ['reason' => 'Nope'])
            ->assertForbidden()->assertJsonPath('code', 'target_is_admin');
        $this->getJson('/api/v1/admin/advocates')->assertOk()->assertJsonPath('data.items.0.has_admin_access', true);
        $this->assertSame(UserStatus::Active, $advocateAdmin->fresh()->status);
    }

    public function test_restrict_revoke_sessions_and_internal_notes(): void
    {
        $owner = $this->ownerAdmin();
        $advocate = $this->advocateWithPractice();
        $this->bearer($advocate);

        $this->asAdmin($owner)->postJson("/api/v1/admin/advocates/{$advocate->uuid}/restrict", ['kind' => 'suspension', 'days' => 3, 'reason' => 'x x'])
            ->assertUnprocessable()->assertJsonValidationErrors('kind');
        $this->postJson("/api/v1/admin/advocates/{$advocate->uuid}/restrict", ['kind' => 'community', 'reason' => 'Off-topic posts'])
            ->assertUnprocessable()->assertJsonValidationErrors('days');
        $this->postJson("/api/v1/admin/advocates/{$advocate->uuid}/restrict", ['kind' => 'community', 'days' => 7, 'reason' => 'Off-topic posts'])
            ->assertCreated()->assertJsonPath('data.kind', 'community');
        $this->assertSame(1, UserRestriction::query()->where('user_id', $advocate->id)->where('kind', 'community')->whereNull('lifted_at')->count());
        $this->assertSame(1, $this->auditCount('advocates.restrict', $advocate->uuid));

        $this->postJson("/api/v1/admin/advocates/{$advocate->uuid}/revoke-sessions", ['reason' => 'Lost phone'])->assertOk();
        $this->assertSame(0, $advocate->tokens()->count());
        $this->assertSame(UserStatus::Active, $advocate->fresh()->status);
        $this->assertTrue($this->notified($advocate, 'account_status.sessions_revoked'));

        $this->postJson("/api/v1/admin/advocates/{$advocate->uuid}/notes", ['body' => ''])->assertUnprocessable();
        $note = $this->postJson("/api/v1/admin/advocates/{$advocate->uuid}/notes", ['body' => 'Called about duplicate account.'])
            ->assertCreated()->json('data.uuid');
        $entry = AdminAuditLog::query()->where('action', 'advocates.note_added')->firstOrFail();
        $this->assertStringNotContainsString('duplicate account', json_encode($entry->changes));

        $detail = $this->getJson("/api/v1/admin/advocates/{$advocate->uuid}")->assertOk()
            ->assertJsonPath('data.notes.0.uuid', $note)
            ->assertJsonPath('data.moderation.active_restrictions', 1);
        $this->assertContains('advocates.restrict', collect($detail->json('data.audit'))->pluck('action')->all());

        // Notes are internal: the advocate's own account payload never carries them.
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')->assertOk()->assertDontSee('duplicate account');
    }

    public function test_bulk_actions_write_one_audit_entry_per_account_and_skip_what_they_cannot_change(): void
    {
        $owner = $this->ownerAdmin();
        $a = $this->advocateWithPractice();
        $b = $this->advocateWithPractice();
        $admin = $this->adminWith(['dashboard.view'], $this->advocateWithPractice());
        $client = $this->clientAccount();
        $missing = fake()->uuid();

        $this->asAdmin($owner, reauth: false)->postJson('/api/v1/admin/advocates/bulk', ['action' => 'suspend', 'users' => [$a->uuid], 'reason' => 'Spam wave'])
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($owner)->postJson('/api/v1/admin/advocates/bulk', ['action' => 'suspend', 'users' => array_fill(0, 101, $a->uuid), 'reason' => 'x x x'])
            ->assertUnprocessable();
        $results = $this->postJson('/api/v1/admin/advocates/bulk', [
            'action' => 'suspend', 'users' => [$a->uuid, $b->uuid, $admin->uuid, $client->uuid, $missing], 'reason' => 'Spam wave',
        ])->assertOk()->assertJsonPath('data.done', 2)->assertJsonPath('data.skipped', 3)->json('data.results');

        $this->assertSame('target_is_admin', collect($results)->firstWhere('uuid', $admin->uuid)['code']);
        $this->assertSame('not_found', collect($results)->firstWhere('uuid', $client->uuid)['code']);
        $this->assertSame(2, $this->auditCount('advocates.suspend'));
        $this->assertSame(UserStatus::Suspended, $a->fresh()->status);
        $this->assertSame(UserStatus::Active, $client->fresh()->status);

        $this->postJson('/api/v1/admin/advocates/bulk', ['action' => 'restore', 'users' => [$a->uuid, $b->uuid], 'reason' => 'Cleared'])
            ->assertOk()->assertJsonPath('data.done', 2);
        $this->assertSame(2, $this->auditCount('advocates.restore'));
    }

    public function test_the_export_needs_re_authentication_guards_formulas_and_is_audited(): void
    {
        $owner = $this->ownerAdmin();
        $this->advocateWithPractice(['name' => '=HYPERLINK("http://evil.test")']);
        $this->advocateWithPractice(['name' => 'Plain Name']);

        $this->asAdmin($owner, reauth: false)->get('/api/v1/admin/advocates/export')->assertForbidden();
        $this->assertSame(0, $this->auditCount('advocates.export'));

        $csv = $this->asAdmin($owner)->get('/api/v1/admin/advocates/export?search=Plain')->assertOk()->streamedContent();
        $this->assertStringContainsString('uuid,name,email', $csv);
        $this->assertStringContainsString('Plain Name', $csv);
        $this->assertStringNotContainsString('HYPERLINK', $csv);

        $all = $this->get('/api/v1/admin/advocates/export')->assertOk()->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $all);
        $this->assertStringNotContainsString(self::CLIENT_RECORD_NAME, $all);
        $this->assertStringNotContainsString(self::CASE_TITLE, $all);
        $entry = AdminAuditLog::query()->where('action', 'advocates.export')->orderBy('id')->firstOrFail();
        $this->assertSame(1, $entry->changes['after']['rows']);
        $this->assertSame('Plain', $entry->changes['after']['filters']['search']);
    }
}
