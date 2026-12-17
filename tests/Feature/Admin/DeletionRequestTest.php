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

/** Account deletion: asking closes the account at once (deactivated, signed out) and the admin list shows it; nothing is erased. */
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

    public function test_deleting_closes_the_account_at_once_and_keeps_every_record(): void
    {
        $advocate = $this->advocateWithPractice();
        $token = $this->bearer($advocate);
        $clients = Client::query()->count();
        $cases = LegalCase::query()->count();

        $this->requestDeletion($advocate, ['reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('confirm');
        $this->requestDeletion($advocate, ['confirm' => false])->assertUnprocessable();
        $this->requestDeletion($advocate)->assertCreated()->assertJsonPath('data.request.status', 'approved')
            ->assertJsonPath('data.request.reason', 'Moving abroad')->assertJsonPath('data.request.erases_data', false);

        $this->assertSame(UserStatus::Deactivated, $advocate->fresh()->status);
        $this->assertSame(0, $advocate->tokens()->count());
        $this->assertSame($clients, Client::query()->count());
        $this->assertSame($cases, LegalCase::query()->count());
        $this->assertNotNull(User::query()->find($advocate->id));

        $this->app['auth']->forgetGuards();
        $this->withHeaders($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->passwordLogin($advocate)->assertForbidden()->assertJsonPath('code', 'account_inactive');

        // The advocates list shows the closed account on its row; the review endpoints are gone.
        $owner = $this->ownerAdmin();
        $this->asAdmin($owner)->getJson('/api/v1/admin/advocates?status=deactivated')->assertOk()
            ->assertJsonPath('data.pagination.total', 1)->assertJsonPath('data.items.0.uuid', $advocate->uuid)
            ->assertJsonPath('data.items.0.status', 'deactivated');
        $this->getJson('/api/v1/admin/advocates/deletion-requests')->assertNotFound();
    }

    public function test_a_client_can_close_their_account_too(): void
    {
        $client = $this->clientAccount();
        $this->requestDeletion($client, ['confirm' => true])->assertCreated()->assertJsonPath('data.request.reason', null);
        $this->assertSame('client', AccountDeletionRequest::query()->firstOrFail()->role);
        $this->assertSame(UserStatus::Deactivated, $client->fresh()->status);
    }

    public function test_admin_accounts_cannot_use_deletion_requests(): void
    {
        $advocateAdmin = $this->adminWith(['dashboard.view'], $this->advocateWithPractice());
        $this->requestDeletion($advocateAdmin)->assertForbidden()->assertJsonPath('code', 'deletion_not_available');

        $console = $this->makeUser(PlatformRole::SuperAdmin);
        $this->requestDeletion($console)->assertForbidden();
        $this->assertSame(0, AccountDeletionRequest::query()->count());
    }
}
