<?php

namespace Tests\Feature\Admin;

use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\AccountDeletionRequest;
use App\Models\Client;
use App\Models\LegalCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PeopleTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 16 group A: account deletion requests (user side and admin review). Approval deactivates; nothing is erased. */
class DeletionRequestTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, PeopleTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    private function requestDeletion(User $user, array $body = ['reason' => 'Moving abroad', 'confirm' => true])
    {
        return $this->withHeaders($this->bearer($user))->postJson('/api/v1/account/deletion-request', $body);
    }

    public function test_an_advocate_requests_sees_and_cancels_a_deletion_request(): void
    {
        $advocate = $this->advocateWithPractice();

        $this->requestDeletion($advocate, ['reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('confirm');
        $this->requestDeletion($advocate, ['confirm' => false])->assertUnprocessable();
        $this->requestDeletion($advocate)->assertCreated()->assertJsonPath('data.request.status', 'pending')
            ->assertJsonPath('data.request.erases_data', false);
        $this->requestDeletion($advocate)->assertStatus(409)->assertJsonPath('code', 'deletion_pending');
        $this->getJson('/api/v1/account/deletion-request')->assertOk()->assertJsonPath('data.request.reason', 'Moving abroad');

        $this->postJson('/api/v1/account/deletion-request/cancel')->assertOk()->assertJsonPath('data.request.status', 'cancelled');
        $this->postJson('/api/v1/account/deletion-request/cancel')->assertNotFound();
        $this->requestDeletion($advocate)->assertCreated();
        $this->assertSame(2, AccountDeletionRequest::query()->where('user_id', $advocate->id)->count());
    }

    public function test_admin_accounts_cannot_use_deletion_requests(): void
    {
        $advocateAdmin = $this->adminWith(['dashboard.view'], $this->advocateWithPractice());
        $this->requestDeletion($advocateAdmin)->assertForbidden()->assertJsonPath('code', 'deletion_not_available');

        $console = $this->makeUser(PlatformRole::SuperAdmin);
        $this->requestDeletion($console)->assertForbidden();
        $this->assertSame(0, AccountDeletionRequest::query()->count());
    }

    public function test_approval_deactivates_the_account_and_keeps_every_record(): void
    {
        $advocate = $this->advocateWithPractice();
        $token = $this->bearer($advocate);
        $this->requestDeletion($advocate)->assertCreated();
        $request = AccountDeletionRequest::query()->firstOrFail();
        $clients = Client::query()->count();
        $cases = LegalCase::query()->count();

        // The client permissions do not cover advocate requests.
        $clientsAdmin = $this->adminWith(['clients.view', 'clients.edit']);
        $this->asAdmin($clientsAdmin)->getJson('/api/v1/admin/advocates/deletion-requests')->assertForbidden();
        $this->getJson('/api/v1/admin/clients/deletion-requests')->assertOk()->assertJsonPath('data.pagination.total', 0);
        $this->postJson("/api/v1/admin/clients/deletion-requests/{$request->uuid}/approve")->assertNotFound();

        $owner = $this->ownerAdmin();
        $list = $this->asAdmin($owner)->getJson('/api/v1/admin/advocates/deletion-requests')->assertOk()
            ->assertJsonPath('data.items.0.uuid', $request->uuid)->assertJsonPath('data.items.0.account.uuid', $advocate->uuid)
            ->assertJsonPath('data.counts.pending', 1);
        $this->assertStringNotContainsString(self::CLIENT_RECORD_NAME, $list->getContent());

        $this->asAdmin($owner, reauth: false)->postJson("/api/v1/admin/advocates/deletion-requests/{$request->uuid}/approve")
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($owner)->postJson("/api/v1/admin/advocates/deletion-requests/{$request->uuid}/approve", ['response' => 'Done as requested.'])
            ->assertOk()->assertJsonPath('data.status', 'approved');

        $this->assertSame(UserStatus::Deactivated, $advocate->fresh()->status);
        $this->assertSame(0, $advocate->tokens()->count());
        $this->assertSame($clients, Client::query()->count());
        $this->assertSame($cases, LegalCase::query()->count());
        $this->assertNotNull(User::query()->find($advocate->id));
        $this->assertTrue($this->notified($advocate, 'deletion.approved'));
        $this->assertSame(1, $this->auditCount('advocates.deletion_approved', $request->uuid));

        $this->app['auth']->forgetGuards();
        $this->withHeaders($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->passwordLogin($advocate)->assertForbidden()->assertJsonPath('code', 'account_inactive');
        $this->asAdmin($owner)->postJson("/api/v1/admin/advocates/deletion-requests/{$request->uuid}/decline", ['response' => 'Too late'])
            ->assertStatus(409)->assertJsonPath('code', 'deletion_closed');
    }

    public function test_a_declined_request_shows_the_response_to_the_client(): void
    {
        $client = $this->clientAccount();
        $this->requestDeletion($client, ['confirm' => true])->assertCreated()->assertJsonPath('data.request.reason', null);
        $request = AccountDeletionRequest::query()->firstOrFail();
        $this->assertSame('client', $request->role);

        $support = $this->adminWith('support_admin');
        $this->asAdmin($support)->postJson("/api/v1/admin/clients/deletion-requests/{$request->uuid}/decline", [])->assertUnprocessable();
        $this->postJson("/api/v1/admin/clients/deletion-requests/{$request->uuid}/decline", ['response' => 'You have an unpaid fee; please contact your advocate first.'])
            ->assertOk()->assertJsonPath('data.status', 'declined');
        $this->assertSame(UserStatus::Active, $client->fresh()->status);
        $this->assertTrue($this->notified($client, 'deletion.declined'));
        $this->assertSame(1, $this->auditCount('clients.deletion_declined', $request->uuid));

        $this->withHeaders($this->bearer($client))->getJson('/api/v1/account/deletion-request')->assertOk()
            ->assertJsonPath('data.request.status', 'declined')
            ->assertJsonPath('data.request.response', 'You have an unpaid fee; please contact your advocate first.');
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/admin/clients/deletion-requests')->assertForbidden()->assertJsonPath('code', 'admin_web_only');
    }
}
