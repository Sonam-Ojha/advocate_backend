<?php

namespace Tests\Feature\Phase18;

use App\Actions\Auth\RegisterUser;
use App\Enums\PlatformRole;
use App\Models\Client;
use App\Models\ClientInvitation;
use App\Models\User;
use App\Notifications\Practice\ClientJoinedNotification;
use App\Services\Practice\ClientInvitations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;
use Throwable;

/**
 * Phase 18 (D6, KNOWN_ISSUES #186): a client with a valid invitation may register while client self-registration is closed;
 * nobody else may. The link is checked (open, not expired, not revoked, not used, client active and unlinked, the contact it was
 * sent to) and used once. An email match links only after the address is verified (#196); an OTP-proven number links at once.
 */
class InvitedClientRegistrationTest extends TestCase
{
    use AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    private string $password;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->password = $this->strongPassword();
        config(['legalworkspace.auth.client_self_registration' => false]); // closed (the console switch has no row: .env default)
        Notification::fake();
    }

    /** @return array{0: User, 1: Client, 2: string} advocate, client record, link token */
    private function invited(array $client = []): array
    {
        $advocate = $this->practiceOwner();
        $record = $this->clientOf($advocate, ['phone' => '+919876543210', 'email' => 'asha.rao@example.test', ...$client]);
        $this->caseOf($advocate, [$record]);
        $link = $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/clients/{$record->uuid}/invitation")->assertCreated()->json('data.link');
        $this->app['auth']->forgetGuards();

        return [$advocate, $record, substr($link, strrpos($link, '/') + 1)];
    }

    private function emailForm(string $email, ?string $token, string $role = 'client'): array
    {
        return ['name' => 'Asha Rao', 'email' => $email, 'role' => $role, 'password' => $this->password,
            'password_confirmation' => $this->password, 'device_name' => 'Pixel', ...($token !== null ? ['invitation_token' => $token] : [])];
    }

    private function otp(string $phone): string
    {
        $this->postJson('/api/v1/auth/otp/send', ['phone' => $phone, 'purpose' => 'register'])->assertOk();

        return (string) $this->otpSender->lastCodeFor($phone);
    }

    public function test_an_invited_client_registers_by_email_while_closed_and_accepts_only_after_verifying_the_address(): void
    {
        config(['legalworkspace.auth.otp.expose_test_code' => true]); // mail is the array mailer in tests: the code comes back
        [$advocate, $record, $token] = $this->invited();

        $response = $this->postJson('/api/v1/auth/register/email', $this->emailForm('Asha.Rao@Example.test', $token))->assertCreated()
            ->assertJsonPath('data.user.roles.0', 'client')
            ->assertJsonPath('data.user.email_verified_at', null)
            ->assertJsonPath('data.invitation.accepted', false)
            ->assertJsonPath('data.invitation.requires', 'email_verification')
            ->assertJsonPath('data.invitation.email_verification.delivery', 'pending_provider')
            ->assertJsonMissingPath('data.invitation.client_name');
        $code = (string) $response->json('data.invitation.email_verification.test_code');

        // A typed email proves nothing (#196): not linked yet, and accepting is refused until the address is verified.
        $user = User::query()->where('email', 'asha.rao@example.test')->firstOrFail();
        $this->assertNull($record->refresh()->user_id);
        $this->assertNull(ClientInvitation::query()->where('client_id', $record->id)->firstOrFail()->accepted_at);
        Notification::assertNotSentTo($advocate, ClientJoinedNotification::class);
        $headers = $this->bearer($user);
        $this->withHeaders($headers)->postJson("/api/v1/invitations/{$token}/accept")->assertForbidden()
            ->assertJsonPath('code', 'invitation_email_unverified');

        $this->withHeaders($headers)->postJson('/api/v1/account/email/verify', ['code' => $code])->assertOk();
        $this->withHeaders($headers)->postJson("/api/v1/invitations/{$token}/accept")->assertOk()->assertJsonPath('data.cases_count', 1);

        $this->assertSame($user->id, $record->refresh()->user_id);
        $invitation = ClientInvitation::query()->where('client_id', $record->id)->firstOrFail();
        $this->assertSame('accepted', $invitation->status());
        $this->assertSame($user->id, $invitation->accepted_by);
        Notification::assertSentTo($advocate, ClientJoinedNotification::class);

        // Used once: the same link cannot make a second account.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/register/email', $this->emailForm('other@example.test', $token))->assertStatus(410)
            ->assertJsonPath('code', 'invitation_accepted')
            ->assertJsonPath('message', __('practice.invitation_used'));
        $this->assertSame(1, User::role(PlatformRole::Client->value)->count());
    }

    public function test_a_mobile_registration_matched_only_by_the_typed_email_waits_for_email_verification(): void
    {
        [, $record, $token] = $this->invited(); // sent to +919876543210 and asha.rao@example.test
        $code = $this->otp('+919822222222');

        $this->postJson('/api/v1/auth/register/mobile', ['phone' => '+919822222222', 'code' => $code, 'name' => 'Asha Rao',
            'email' => 'asha.rao@example.test', 'role' => 'client', 'invitation_token' => $token])->assertCreated()
            ->assertJsonPath('data.invitation.accepted', false)
            ->assertJsonPath('data.invitation.requires', 'email_verification');
        $this->assertNull($record->refresh()->user_id);
    }

    public function test_an_invited_client_registers_with_the_otp_verified_invited_number_and_is_linked_at_once(): void
    {
        [$advocate, $record, $token] = $this->invited();
        $code = $this->otp('+919876543210');

        $this->postJson('/api/v1/auth/register/mobile', ['phone' => '+91 98765 43210', 'code' => $code, 'name' => 'Asha Rao',
            'role' => 'client', 'invitation_token' => $token])->assertCreated()
            ->assertJsonPath('data.invitation.accepted', true)
            ->assertJsonPath('data.invitation.client_name', $record->name)
            ->assertJsonPath('data.invitation.cases_count', 1);
        Notification::assertSentTo($advocate, ClientJoinedNotification::class);

        $this->assertNotNull($record->refresh()->user_id);
        $this->assertNotNull(User::query()->find($record->user_id)?->phone_verified_at);
    }

    public function test_everyone_else_stays_blocked_while_client_registration_is_closed(): void
    {
        [, , $token] = $this->invited();

        // No invitation.
        $this->postJson('/api/v1/auth/register/email', $this->emailForm('walk-in@example.test', null))->assertForbidden()
            ->assertJsonPath('code', 'client_invitation_required');
        // An unknown or malformed link.
        $this->postJson('/api/v1/auth/register/email', $this->emailForm('walk-in@example.test', str_repeat('x', 48)))->assertNotFound()
            ->assertJsonPath('code', 'invitation_invalid');
        $this->postJson('/api/v1/auth/register/email', $this->emailForm('walk-in@example.test', 'short'))->assertNotFound()
            ->assertJsonPath('code', 'invitation_invalid');
        $this->postJson('/api/v1/auth/register/email', $this->emailForm('walk-in@example.test', str_repeat('y', 200)))->assertUnprocessable()
            ->assertJsonValidationErrors('invitation_token');
        // A valid link, but someone else's contact.
        $this->postJson('/api/v1/auth/register/email', $this->emailForm('walk-in@example.test', $token))->assertForbidden()
            ->assertJsonPath('code', 'invitation_mismatch')
            ->assertJsonPath('message', __('practice.invitation_register_mismatch'));
        // An advocate cannot use a client invitation (and advocate registration follows its own switch).
        $this->postJson('/api/v1/auth/register/email', $this->emailForm('asha.rao@example.test', $token, 'advocate'))->assertUnprocessable()
            ->assertJsonValidationErrors('invitation_token');

        $this->assertDatabaseMissing('users', ['email' => 'walk-in@example.test']);
        $this->assertDatabaseMissing('users', ['email' => 'asha.rao@example.test']);
        $this->assertNull(ClientInvitation::query()->firstOrFail()->accepted_at);
    }

    public function test_a_mobile_registration_on_another_number_is_refused_before_the_otp_is_used(): void
    {
        [, , $token] = $this->invited(['email' => null]);
        $code = $this->otp('+919811111111');
        $form = ['phone' => '+919811111111', 'code' => $code, 'name' => 'Not Invited', 'role' => 'client', 'invitation_token' => $token];

        $this->postJson('/api/v1/auth/register/mobile', $form)->assertForbidden()->assertJsonPath('code', 'invitation_mismatch');
        // An email typed in the form does not help when the invitation went to a phone only.
        $this->postJson('/api/v1/auth/register/mobile', [...$form, 'email' => 'asha.rao@example.test'])->assertForbidden();
        $this->assertSame(0, User::query()->where('phone', '+919811111111')->count());
        $this->assertDatabaseHas('otp_codes', ['phone' => '+919811111111', 'consumed_at' => null]);
    }

    public function test_expired_revoked_and_archived_invitations_are_refused(): void
    {
        [, $record, $token] = $this->invited();
        $invitation = ClientInvitation::query()->where('client_id', $record->id)->firstOrFail();

        $invitation->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->postJson('/api/v1/auth/register/email', $this->emailForm('asha.rao@example.test', $token))->assertStatus(410)
            ->assertJsonPath('code', 'invitation_expired');

        $invitation->forceFill(['expires_at' => now()->addDay(), 'revoked_at' => now()])->save();
        $this->postJson('/api/v1/auth/register/email', $this->emailForm('asha.rao@example.test', $token))->assertStatus(410)
            ->assertJsonPath('code', 'invitation_revoked');

        $invitation->forceFill(['revoked_at' => null])->save();
        $record->forceFill(['archived_at' => now()])->save();
        $this->postJson('/api/v1/auth/register/email', $this->emailForm('asha.rao@example.test', $token))->assertStatus(410)
            ->assertJsonPath('code', 'invitation_revoked');

        $record->forceFill(['archived_at' => null, 'user_id' => $this->makeUser(PlatformRole::Client)->id])->save();
        $this->postJson('/api/v1/auth/register/email', $this->emailForm('asha.rao@example.test', $token))->assertStatus(409)
            ->assertJsonPath('code', 'client_already_linked');

        $this->assertDatabaseMissing('users', ['email' => 'asha.rao@example.test']);
    }

    public function test_a_claim_that_fails_inside_the_transaction_leaves_no_account(): void
    {
        [, $record, $token] = $this->invited();
        $invitations = app(ClientInvitations::class);
        $invitation = $invitations->forRegistration($token, 'asha.rao@example.test', null);

        // Another account takes the client record between the check and the claim (a concurrent registration).
        $record->forceFill(['user_id' => $this->makeUser(PlatformRole::Client)->id])->save();

        $refused = false;
        try {
            app(RegisterUser::class)->handle(PlatformRole::Client, ['name' => 'Asha Rao', 'email' => 'asha.rao@example.test',
                'password' => $this->password, 'locale' => 'en'], fn (User $user) => $invitations->claim($user, $invitation));
        } catch (Throwable) {
            $refused = true;
        }
        $this->assertTrue($refused, 'The claim should have been refused.');
        $this->assertDatabaseMissing('users', ['email' => 'asha.rao@example.test']);
        $this->assertNull($invitation->refresh()->accepted_at);
    }

    public function test_with_registration_open_the_invitation_is_still_checked_and_plain_client_sign_ups_are_refused(): void
    {
        config(['legalworkspace.auth.client_self_registration' => true]);
        [, $record, $token] = $this->invited();

        $this->postJson('/api/v1/auth/register/email', $this->emailForm('someone@example.test', $token))->assertForbidden()
            ->assertJsonPath('code', 'invitation_mismatch');
        $this->postJson('/api/v1/auth/register/email', $this->emailForm('asha.rao@example.test', $token))->assertCreated()
            ->assertJsonPath('data.invitation.accepted', false);
        $this->assertNull($record->refresh()->user_id); // waits for the verified address, as while closed

        // Owner rule 2026-12-15: the client switch no longer opens plain client sign-ups; an invitation is always needed.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/register/email', $this->emailForm('someone@example.test', null))->assertForbidden()
            ->assertJsonPath('code', 'client_invitation_required');
        $this->assertDatabaseMissing('users', ['email' => 'someone@example.test']);
    }

    public function test_an_existing_client_account_still_accepts_an_invitation_while_registration_is_closed(): void
    {
        [, $record, $token] = $this->invited();
        $existing = $this->makeUser(PlatformRole::Client, ['email' => 'asha.rao@example.test', 'email_verified_at' => null]);

        $this->withHeaders($this->bearer($existing))->postJson("/api/v1/invitations/{$token}/accept")->assertForbidden()
            ->assertJsonPath('code', 'invitation_email_unverified');
        $existing->forceFill(['email_verified_at' => now()])->save();
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($existing))->postJson("/api/v1/invitations/{$token}/accept")->assertOk();
        $this->assertSame($existing->id, $record->refresh()->user_id);

        // Advocates stay blocked by their own switch whatever the client switch says.
        config(['legalworkspace.auth.advocate_self_registration' => false]);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/register/email', $this->emailForm('new-advocate@example.test', null, 'advocate'))->assertForbidden()
            ->assertJsonPath('code', 'advocate_registration_disabled');
    }
}
