<?php

namespace Tests\Feature\Admin;

use App\Enums\UserStatus;
use App\Models\ContentReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PeopleTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 16 group A: client portal account management (list, detail, suspend / restore / sign out, notes, export). */
class ClientManagementAdminTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, PeopleTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    /** A client portal account linked to two practices (the practice-side client records carry other names). */
    private function linkedClient(array $attributes = []): User
    {
        $user = $this->clientAccount($attributes);
        foreach ([$this->advocateWithPractice(), $this->advocateWithPractice()] as $advocate) {
            $this->clientOf($advocate, ['name' => self::CLIENT_RECORD_NAME])->forceFill(['user_id' => $user->id])->save();
        }

        return $user;
    }

    private function reportAbout(User $subject, User $reporter, string $reason = 'harassment'): void
    {
        ContentReport::query()->create([
            'reporter_id' => $reporter->id, 'subject_type' => 'user', 'subject_id' => $subject->id, 'subject_uuid' => $subject->uuid,
            'subject_user_id' => $subject->id, 'reason' => $reason, 'status' => 'open', 'snapshot' => ['text' => 'Snapshot secret words'],
        ]);
    }

    public function test_the_list_and_detail_show_account_data_and_counts_only(): void
    {
        $admin = $this->adminWith('support_admin');
        $client = $this->linkedClient(['name' => 'Meera Joshi']);
        $quiet = $this->clientAccount(['name' => 'Quiet Client']);
        $this->reportAbout($client, $this->advocateWithPractice());

        $list = $this->asAdmin($admin)->getJson('/api/v1/admin/clients')->assertOk()->assertJsonPath('data.pagination.total', 2);
        $row = collect($list->json('data.items'))->firstWhere('uuid', $client->uuid);
        $this->assertSame(2, $row['linked_advocates']);
        $this->assertSame(1, $row['open_reports']);
        $this->assertStringNotContainsString(self::CLIENT_RECORD_NAME, $list->getContent());

        $this->getJson('/api/v1/admin/clients?reported=1')->assertJsonPath('data.pagination.total', 1)->assertJsonPath('data.items.0.uuid', $client->uuid);
        $this->getJson('/api/v1/admin/clients?reported=0')->assertJsonPath('data.items.0.uuid', $quiet->uuid);
        $this->getJson('/api/v1/admin/clients?search=meera')->assertJsonPath('data.pagination.total', 1);
        $this->getJson('/api/v1/admin/clients?search='.substr((string) $client->phone, -6))->assertJsonPath('data.items.0.uuid', $client->uuid);

        $detail = $this->getJson("/api/v1/admin/clients/{$client->uuid}")->assertOk()
            ->assertJsonPath('data.counts.linked_advocates', 2)
            ->assertJsonPath('data.moderation.open_reports', 1)
            ->assertJsonPath('data.moderation.open_reports_by_reason.harassment', 1);
        foreach ([self::CLIENT_RECORD_NAME, self::CASE_TITLE, 'Snapshot secret words'] as $secret) {
            $this->assertStringNotContainsString($secret, $detail->getContent());
        }

        // Cross-role uuids are 404 on both sides.
        $advocate = $this->advocateWithPractice();
        $this->getJson("/api/v1/admin/clients/{$advocate->uuid}")->assertNotFound();
        $this->asAdmin($this->ownerAdmin())->getJson("/api/v1/admin/advocates/{$client->uuid}")->assertNotFound();
    }

    public function test_suspend_restore_and_revoke_sessions_need_their_permission_and_re_authentication(): void
    {
        $client = $this->linkedClient();
        $token = $this->bearer($client);

        $support = $this->adminWith('support_admin'); // clients.view + clients.edit, no clients.suspend
        $this->asAdmin($support)->postJson("/api/v1/admin/clients/{$client->uuid}/suspend", ['reason' => 'Abuse'])
            ->assertForbidden()->assertJsonPath('meta.permission', 'clients.suspend');
        $this->postJson("/api/v1/admin/clients/{$client->uuid}/notes", ['body' => 'Asked for a callback.'])->assertCreated();

        $suspender = $this->adminWith(['clients.view', 'clients.suspend']);
        $this->asAdmin($suspender, reauth: false)->postJson("/api/v1/admin/clients/{$client->uuid}/suspend", ['reason' => 'Abuse'])
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($suspender)->postJson("/api/v1/admin/clients/{$client->uuid}/suspend", ['reason' => 'Abusive messages'])->assertOk();
        $this->assertSame(UserStatus::Suspended, $client->fresh()->status);
        $this->assertSame(1, $this->auditCount('clients.suspend', $client->uuid));
        $this->assertTrue($this->notified($client, 'account_status.suspended'));

        $this->app['auth']->forgetGuards();
        $this->withHeaders($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->passwordLogin($client)->assertForbidden()->assertJsonPath('code', 'account_inactive');

        $this->asAdmin($suspender)->postJson("/api/v1/admin/clients/{$client->uuid}/restore", ['reason' => 'Resolved'])->assertOk()
            ->assertJsonPath('data.status', 'active');
        $this->passwordLogin($client)->assertOk();
        $this->asAdmin($suspender)->postJson("/api/v1/admin/clients/{$client->uuid}/revoke-sessions", ['reason' => 'Shared device'])->assertOk();
        $this->assertSame(0, $client->tokens()->count());
        $this->assertSame(1, $this->auditCount('clients.revoke_sessions', $client->uuid));

        $this->withHeaders($this->bearer($client))->getJson('/api/v1/admin/clients')->assertForbidden()->assertJsonPath('code', 'admin_web_only');
    }

    public function test_the_export_needs_re_authentication_and_is_audited(): void
    {
        $owner = $this->ownerAdmin();
        $this->linkedClient(['name' => '@SUM(1+1)']);

        $this->asAdmin($owner, reauth: false)->get('/api/v1/admin/clients/export')->assertForbidden();
        $exporter = $this->adminWith(['clients.view']);
        $this->asAdmin($exporter)->get('/api/v1/admin/clients/export')->assertForbidden();

        $csv = $this->asAdmin($owner)->get('/api/v1/admin/clients/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('uuid,name,email,phone,status,linked_advocates', $csv);
        $this->assertStringContainsString("'@SUM", $csv);
        $this->assertStringNotContainsString(self::CLIENT_RECORD_NAME, $csv);
        $this->assertSame(1, $this->auditCount('clients.export'));
    }
}
