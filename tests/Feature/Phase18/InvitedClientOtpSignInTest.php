<?php

namespace Tests\Feature\Phase18;

use App\Enums\PlatformRole;
use App\Models\Client;
use App\Models\ClientInvitation;
use App\Models\User;
use App\Notifications\Practice\ClientJoinedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Owner decision 2026-12-23 ("ikdam easy"): an invited client signs in with the invited mobile number and the OTP, with no link to
 * paste. The first sign-in makes the client account and links the invitations of that number; a later invitation is linked at the
 * next sign-in. Numbers nobody invited still receive nothing, and the website never makes a client account.
 */
class InvitedClientOtpSignInTest extends TestCase
{
    use AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    private const PHONE = '+919876543210';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        config(['legalworkspace.auth.client_self_registration' => false]);
        Notification::fake();
    }

    /** @return array{0: User, 1: Client} advocate and the invited client record (with one case) */
    private function invite(string $phone = self::PHONE, array $client = []): array
    {
        $advocate = $this->practiceOwner();
        $record = $this->clientOf($advocate, ['name' => 'Raj Kumar Dubey', 'phone' => $phone, 'preferred_locale' => 'hi', ...$client]);
        $this->caseOf($advocate, [$record]);
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/clients/{$record->uuid}/invitation")->assertCreated();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return [$advocate, $record];
    }

    private function sendCode(string $phone = self::PHONE): ?string
    {
        $this->postJson('/api/v1/auth/otp/send', ['phone' => $phone, 'purpose' => 'login'])->assertOk();

        return $this->otpSender->lastCodeFor($phone);
    }

    public function test_an_invited_number_signs_in_with_the_otp_and_becomes_the_linked_client(): void
    {
        [$advocate, $record] = $this->invite();

        $code = $this->sendCode();
        $this->assertNotNull($code, 'the invited number gets a code although it has no account yet');

        $this->postJson('/api/v1/auth/otp/login', ['phone' => '98765 43210', 'code' => $code])->assertOk()
            ->assertJsonStructure(['data' => ['token']])
            ->assertJsonPath('data.user.roles.0', 'client')
            ->assertJsonPath('data.user.name', 'Raj Kumar Dubey')
            ->assertJsonPath('data.invitation.accepted', true)
            ->assertJsonPath('data.invitation.client_name', 'Raj Kumar Dubey')
            ->assertJsonPath('data.invitation.cases_count', 1);

        $user = User::query()->where('phone', self::PHONE)->firstOrFail();
        $this->assertTrue($user->hasRole(PlatformRole::Client->value));
        $this->assertNotNull($user->phone_verified_at);
        $this->assertSame('hi', $user->preferred_locale, 'the language of the advocate\'s client record');
        $this->assertSame($user->id, $record->refresh()->user_id);
        $this->assertSame('accepted', ClientInvitation::query()->where('client_id', $record->id)->firstOrFail()->status());
        Notification::assertSentTo($advocate, ClientJoinedNotification::class);

        // Next time it is an ordinary sign-in of the same account.
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->travel(2)->minutes();
        $this->postJson('/api/v1/auth/otp/login', ['phone' => self::PHONE, 'code' => $this->sendCode()])->assertOk()
            ->assertJsonPath('data.user.uuid', $user->uuid)
            ->assertJsonMissingPath('data.invitation');
        $this->assertSame(1, User::query()->where('phone', self::PHONE)->count());
    }

    public function test_a_number_nobody_invited_receives_nothing_and_no_account_is_made(): void
    {
        $this->invite();

        $this->assertNull($this->sendCode('+919800000000'));
        $this->postJson('/api/v1/auth/otp/login', ['phone' => '+919800000000', 'code' => '123456'])->assertUnprocessable()
            ->assertJsonValidationErrors('code');
        $this->assertDatabaseMissing('users', ['phone' => '+919800000000']);
    }

    public function test_a_closed_invitation_or_an_archived_client_does_not_sign_in(): void
    {
        [$advocate, $record] = $this->invite();
        $this->withHeaders($this->bearer($advocate))->deleteJson("/api/v1/clients/{$record->uuid}/invitation")->assertOk();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->assertNull($this->sendCode(), 'revoked');

        [, $other] = $this->invite('+919811111111');
        $this->travel(8)->days();
        $this->assertNull($this->sendCode('+919811111111'), 'expired');
        $this->travelBack();

        [, $archived] = $this->invite('+919822222222');
        $archived->forceFill(['archived_at' => now()])->save();
        $this->assertNull($this->sendCode('+919822222222'), 'archived client');

        $this->assertSame(0, User::role(PlatformRole::Client->value)->count());
        $this->assertNull($other->refresh()->user_id);
    }

    public function test_the_website_never_makes_a_client_account(): void
    {
        [, $record] = $this->invite();

        $this->fromWeb()->postJson('/api/v1/auth/otp/send', ['phone' => self::PHONE, 'purpose' => 'login'])->assertOk();
        $this->assertNull($this->otpSender->lastCodeFor(self::PHONE), 'no code is sent for a client sign-up on the website');

        // Even with a code from the app, the website refuses to make the account.
        $this->flushHeaders(); // the app again
        $this->travel(2)->minutes();
        $code = $this->sendCode();
        $this->assertNotNull($code);
        $this->fromWeb()->postJson('/api/v1/auth/otp/login', ['phone' => self::PHONE, 'code' => $code])->assertForbidden()
            ->assertJsonPath('code', 'client_app_only');
        $this->assertDatabaseMissing('users', ['phone' => self::PHONE]);
        $this->assertNull($record->refresh()->user_id);
    }

    public function test_every_invitation_of_the_number_is_linked_and_a_later_one_at_the_next_sign_in(): void
    {
        [, $first] = $this->invite();
        [, $second] = $this->invite(client: ['name' => 'R. K. Dubey']);

        $this->postJson('/api/v1/auth/otp/login', ['phone' => self::PHONE, 'code' => $this->sendCode()])->assertOk()
            ->assertJsonPath('data.user.name', 'R. K. Dubey'); // the newest invitation's record
        $user = User::query()->where('phone', self::PHONE)->firstOrFail();
        $this->assertSame([$user->id, $user->id], [$first->refresh()->user_id, $second->refresh()->user_id]);

        // A third advocate invites the same number later: the next sign-in links it too.
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        [$third, $later] = $this->invite();
        $this->travel(2)->minutes();
        $this->postJson('/api/v1/auth/otp/login', ['phone' => self::PHONE, 'code' => $this->sendCode()])->assertOk()
            ->assertJsonPath('data.user.uuid', $user->uuid);
        $this->assertSame($user->id, $later->refresh()->user_id);
        Notification::assertSentTo($third, ClientJoinedNotification::class);
    }

    public function test_an_advocate_signing_in_is_never_linked_to_a_client_invitation(): void
    {
        $advocate = $this->makeUser(PlatformRole::Advocate, ['phone' => self::PHONE]);
        [, $record] = $this->invite();

        $this->postJson('/api/v1/auth/otp/login', ['phone' => self::PHONE, 'code' => $this->sendCode()])->assertOk()
            ->assertJsonPath('data.user.uuid', $advocate->uuid);
        $this->assertNull($record->refresh()->user_id);
    }
}
