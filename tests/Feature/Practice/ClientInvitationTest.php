<?php

namespace Tests\Feature\Practice;

use App\Enums\PlatformRole;
use App\Models\AdvocateStatistic;
use App\Models\ClientInvitation;
use App\Notifications\Practice\ClientInvitationMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

class ClientInvitationTest extends TestCase
{
    use AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        config(['legalworkspace.frontend.app_url' => 'http://localhost:5173']);
    }

    private function token(string $link): string
    {
        return substr($link, strrpos($link, '/') + 1);
    }

    public function test_advocate_creates_an_invitation_link_and_it_is_emailed(): void
    {
        Notification::fake();
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate, ['phone' => '+919811111111', 'email' => 'ravi@example.test', 'preferred_locale' => 'hi']);

        $response = $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/clients/{$client->uuid}/invitation")->assertCreated();

        $link = $response->json('data.link');
        $this->assertStringStartsWith('http://localhost:5173/invite/', $link);
        $response->assertJsonPath('data.invitation.status', 'pending')
            ->assertJsonPath('data.invitation.email_status', 'sent')
            ->assertJsonPath('data.invitation.sms_status', 'pending_provider');
        $this->assertArrayNotHasKey('token_hash', $response->json('data.invitation'));

        // Only the hash is stored.
        $this->assertDatabaseMissing('client_invitations', ['token_hash' => $this->token($link)]);
        $this->assertDatabaseHas('client_invitations', ['token_hash' => hash('sha256', $this->token($link))]);

        Notification::assertSentTo(new AnonymousNotifiable, ClientInvitationMail::class, function ($notification, $channels, $notifiable) {
            return $notifiable->routes['mail'] === 'ravi@example.test' && $notification->locale === 'hi';
        });

        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/clients/{$client->uuid}")
            ->assertJsonPath('data.client.portal.status', 'invited');
        $this->assertSame(1, AdvocateStatistic::where('advocate_id', $advocate->id)->value('invitations_sent'));
    }

    public function test_a_new_link_replaces_the_previous_one(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate, ['email' => null]);
        $headers = $this->bearer($advocate);

        $first = $this->token($this->withHeaders($headers)->postJson("/api/v1/clients/{$client->uuid}/invitation")->json('data.link'));
        $this->withHeaders($headers)->postJson("/api/v1/clients/{$client->uuid}/invitation")->assertCreated()->assertJsonPath('data.invitation.email_status', 'not_sent');

        $this->getJson("/api/v1/invitations/{$first}")->assertOk()->assertJsonPath('data.status', 'revoked');
    }

    public function test_invitation_needs_contact_details_and_an_unlinked_active_client(): void
    {
        $advocate = $this->practiceOwner();
        $headers = $this->bearer($advocate);

        $noContact = $this->clientOf($advocate, ['phone' => null, 'email' => null]);
        $this->withHeaders($headers)->postJson("/api/v1/clients/{$noContact->uuid}/invitation")->assertUnprocessable()->assertJsonPath('code', 'client_contact_required');

        $linked = $this->clientOf($advocate);
        $linked->forceFill(['user_id' => $this->makeUser(PlatformRole::Client)->id])->save();
        $this->withHeaders($headers)->postJson("/api/v1/clients/{$linked->uuid}/invitation")->assertStatus(409)->assertJsonPath('code', 'client_already_linked');

        $archived = $this->clientOf($advocate);
        $archived->forceFill(['archived_at' => now()])->save();
        $this->withHeaders($headers)->postJson("/api/v1/clients/{$archived->uuid}/invitation")->assertStatus(409)->assertJsonPath('code', 'client_archived');
    }

    public function test_public_lookup_reveals_only_masked_details(): void
    {
        $advocate = $this->practiceOwner(['name' => 'Asha Verma']);
        $client = $this->clientOf($advocate, ['name' => 'Ravi Kumar', 'phone' => '+919811112345', 'email' => 'ravi@example.test']);
        $token = $this->token($this->withHeaders($this->bearer($advocate))->postJson("/api/v1/clients/{$client->uuid}/invitation")->json('data.link'));
        $this->app['auth']->forgetGuards();

        $data = $this->getJson("/api/v1/invitations/{$token}")->assertOk()->json('data');
        $this->assertSame([
            'status' => 'pending',
            'client_name' => 'Ravi Kumar',
            'advocate_name' => 'Asha Verma',
            'practice_name' => 'Asha Verma',
            'phone_hint' => '•••••••••2345',
            'email_hint' => 'r•••@example.test',
            'expires_at' => ClientInvitation::first()->expires_at->toIso8601String(),
        ], $data);

        $this->getJson('/api/v1/invitations/'.str_repeat('x', 48))->assertNotFound()->assertJsonPath('code', 'invitation_invalid');
    }

    public function test_client_with_the_invited_verified_phone_accepts_and_sees_the_cases(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate, ['phone' => '+919811111111', 'email' => null]);
        $case = $this->caseOf($advocate, [$client], ['title' => 'Kumar v. Kumar']);
        $token = $this->token($this->withHeaders($this->bearer($advocate))->postJson("/api/v1/clients/{$client->uuid}/invitation")->json('data.link'));

        $user = $this->makeUser(PlatformRole::Client, ['phone' => '+919811111111', 'phone_verified_at' => now(), 'email' => null]);
        $headers = $this->bearer($user);

        $this->withHeaders($headers)->getJson('/api/v1/my/cases')->assertJsonPath('data.pagination.total', 0);
        $this->withHeaders($headers)->postJson("/api/v1/invitations/{$token}/accept")->assertOk()
            ->assertJsonPath('data.client_name', $client->name)
            ->assertJsonPath('data.cases_count', 1);

        $this->assertSame($user->id, $client->fresh()->user_id);
        $this->withHeaders($headers)->getJson('/api/v1/my/cases')->assertJsonPath('data.items.0.uuid', $case->uuid);
        $this->withHeaders($headers)->postJson("/api/v1/invitations/{$token}/accept")->assertStatus(410)->assertJsonPath('code', 'invitation_accepted');

        // The advocate is told, and the counts follow.
        $this->assertSame('practice.client_joined', $advocate->notifications()->first()->data['kind']);
        $stats = AdvocateStatistic::where('advocate_id', $advocate->id)->first();
        $this->assertSame([1, 1, 1], [$stats->invitations_sent, $stats->invitations_accepted, $stats->clients_with_portal]);
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/clients/{$client->uuid}")
            ->assertJsonPath('data.client.portal.status', 'linked')
            ->assertJsonPath('data.invitations.0.status', 'accepted');
    }

    public function test_accepting_with_a_matching_email(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate, ['phone' => null, 'email' => 'ravi@example.test']);
        $token = $this->token($this->withHeaders($this->bearer($advocate))->postJson("/api/v1/clients/{$client->uuid}/invitation")->json('data.link'));
        $user = $this->makeUser(PlatformRole::Client, ['email' => 'RAVI@example.test']); // the factory verifies the email

        $this->withHeaders($this->bearer($user))->postJson("/api/v1/invitations/{$token}/accept")->assertOk();
    }

    public function test_accept_is_refused_for_another_account_an_unverified_phone_or_an_advocate(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate, ['phone' => '+919811111111', 'email' => 'ravi@example.test']);
        $token = $this->token($this->withHeaders($this->bearer($advocate))->postJson("/api/v1/clients/{$client->uuid}/invitation")->json('data.link'));

        $stranger = $this->makeUser(PlatformRole::Client, ['phone' => '+919899999999', 'phone_verified_at' => now(), 'email' => 'other@example.test']);
        $this->withHeaders($this->bearer($stranger))->postJson("/api/v1/invitations/{$token}/accept")->assertForbidden()->assertJsonPath('code', 'invitation_mismatch');

        $unverified = $this->makeUser(PlatformRole::Client, ['phone' => '+919811111111', 'phone_verified_at' => null, 'email' => null]);
        $this->withHeaders($this->bearer($unverified))->postJson("/api/v1/invitations/{$token}/accept")->assertForbidden();

        $this->withHeaders($this->bearer($this->practiceOwner(['email' => 'ravi@example.test'])))->postJson("/api/v1/invitations/{$token}/accept")->assertForbidden();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/v1/invitations/{$token}/accept")->assertUnauthorized();

        $this->assertNull($client->fresh()->user_id);
    }

    public function test_expired_and_revoked_links_are_refused(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate, ['email' => 'ravi@example.test']);
        $headers = $this->bearer($advocate);
        $user = $this->makeUser(PlatformRole::Client, ['email' => 'ravi@example.test']);

        $token = $this->token($this->withHeaders($headers)->postJson("/api/v1/clients/{$client->uuid}/invitation")->json('data.link'));
        $this->travel(8)->days();
        $this->getJson("/api/v1/invitations/{$token}")->assertJsonPath('data.status', 'expired');
        $this->withHeaders($this->bearer($user))->postJson("/api/v1/invitations/{$token}/accept")->assertStatus(410)->assertJsonPath('code', 'invitation_expired');
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/clients/{$client->uuid}")->assertJsonPath('data.client.portal.status', 'expired');

        $token = $this->token($this->withHeaders($this->bearer($advocate))->postJson("/api/v1/clients/{$client->uuid}/invitation")->json('data.link'));
        $this->withHeaders($this->bearer($advocate))->deleteJson("/api/v1/clients/{$client->uuid}/invitation")->assertOk();
        $this->withHeaders($this->bearer($user))->postJson("/api/v1/invitations/{$token}/accept")->assertStatus(410)->assertJsonPath('code', 'invitation_revoked');
    }
}
