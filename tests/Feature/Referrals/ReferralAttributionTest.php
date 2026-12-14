<?php

namespace Tests\Feature\Referrals;

use App\Enums\PlatformReferralStatus;
use App\Models\PlatformReferral;
use App\Models\ReferralCampaign;
use App\Models\ReferralCode;
use App\Services\Referrals\PlatformReferrals;
use App\Services\Referrals\ReferralCodes;
use App\Services\Referrals\ReferralRules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 (D13): referral codes, share links and attribution at registration (silent, never blocking, one per referee). */
class ReferralAttributionTest extends TestCase
{
    use AuthTestHelpers, PracticeTestHelpers, ReferralTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        config(['legalworkspace.frontend.app_url' => 'https://app.example.test', 'legalworkspace.referrals.register_path' => '/register']);
    }

    public function test_a_code_is_made_on_demand_once_per_user_from_an_unambiguous_alphabet(): void
    {
        $this->enableProgram();
        $advocate = $this->advocate();
        $client = $this->client();

        $first = $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/referral')->assertOk()
            ->assertJsonPath('data.enabled', true)->json('data');
        $this->assertMatchesRegularExpression('/^['.ReferralCodes::ALPHABET.']{8}$/', $first['code']);
        $this->assertSame('https://app.example.test/register?ref='.$first['code'], $first['link']);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/referral')->assertJsonPath('data.code', $first['code']);
        $this->assertSame(1, ReferralCode::query()->count());

        // Clients have their own route; the advocate billing route is not theirs.
        $clientCode = $this->withHeaders($this->bearer($client))->getJson('/api/v1/my/referral')->assertOk()->json('data.code');
        $this->assertNotSame($first['code'], $clientCode);
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/billing/referral')->assertForbidden();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/my/referral')->assertForbidden();

        foreach (range(1, 30) as $_) {
            $this->assertDoesNotMatchRegularExpression('/[01OIL]/', app(ReferralCodes::class)->for($this->client())->code);
        }
    }

    public function test_no_code_is_shown_while_the_program_is_off(): void
    {
        $advocate = $this->advocate();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/referral')->assertOk()
            ->assertJsonPath('data.enabled', false)->assertJsonPath('data.code', null)->assertJsonPath('data.link', null);
        $this->assertSame(0, ReferralCode::query()->count());
    }

    public function test_a_valid_code_attributes_the_new_account(): void
    {
        $this->enableProgram();
        $referrer = $this->advocate();
        $code = $this->codeOf($referrer);

        $referee = $this->registerWith(strtolower($code));
        $referral = $this->referralOf($referee);
        $this->assertNotNull($referral);
        $this->assertSame($referrer->id, $referral->referrer_id);
        $this->assertSame(PlatformReferralStatus::Registered, $referral->status);
        $this->assertSame($code, $referral->code);
        $this->assertNotNull($referral->referee_email_hash);
        $this->assertNotSame($referee->email, $referral->referee_email_hash);

        // The share link's "ref" parameter works too.
        $other = $this->registerWith(null, ['ref' => $code]);
        $this->assertNotNull($this->referralOf($other));
    }

    public function test_invalid_codes_and_a_closed_program_are_ignored_silently(): void
    {
        $referrer = $this->advocate();
        $this->enableProgram();
        $code = $this->codeOf($referrer);

        foreach (['NOPE2345', 'x', str_repeat('A', 200), '<script>'] as $bad) {
            $this->registerResponse($bad, ['email' => 'bad'.bin2hex(random_bytes(3)).'@example.test'])->assertCreated();
        }
        $this->registerResponse(null, ['email' => 'arr@example.test', 'referral_code' => ['A']])->assertCreated();

        ReferralCode::query()->update(['disabled_at' => now()]);
        $this->registerWith($code);
        ReferralCode::query()->update(['disabled_at' => null]);

        $this->enableProgram(['enabled' => false]);
        $this->registerWith($code);

        $this->enableProgram(['enabled' => true, 'starts_at' => now()->addDay()]);
        $this->registerWith($code);
        $this->enableProgram(['starts_at' => now()->subMonth(), 'ends_at' => now()->subDay()]);
        $this->registerWith($code);

        $referrer->forceFill(['status' => 'suspended'])->save();
        $this->enableProgram(['ends_at' => null]);
        $this->registerWith($code);

        $this->assertSame(0, PlatformReferral::query()->count());
    }

    public function test_self_referral_is_rejected_by_user_phone_or_email_hash(): void
    {
        $this->enableProgram();
        $rules = app(ReferralRules::class);
        $referrer = $this->advocate(['email' => 'arjun.mehta@gmail.com', 'phone' => '+919812345678']);

        $this->assertSame(ReferralRules::SELF_REFERRAL, $rules->abuse($referrer, $referrer, null, null));
        $other = $this->advocate(['phone' => null, 'email' => null]);
        $this->assertSame(ReferralRules::SAME_PHONE, $rules->abuse($referrer, $other, ReferralRules::phoneHash('+91 98123 45678'), null));
        $this->assertSame(ReferralRules::SAME_EMAIL, $rules->abuse($referrer, $other, null, ReferralRules::emailHash('ArjunMehta+promo@googlemail.com')));
        $this->assertNull($rules->abuse($referrer, $other, ReferralRules::phoneHash('+919800000001'), ReferralRules::emailHash('someone@gmail.com')));

        // At registration: the same mailbox written differently is kept as a rejected referral with its reason code.
        $referee = $this->registerWith($this->codeOf($referrer), ['email' => 'Arjun.Mehta+second@gmail.com']);
        $referral = $this->referralOf($referee);
        $this->assertSame(PlatformReferralStatus::Rejected, $referral->status);
        $this->assertSame(ReferralRules::SAME_EMAIL, $referral->rejection_reason);
        $this->assertNotNull($referral->rejected_at);

        // An attribution of the referrer to their own code is refused as well.
        $this->assertSame(PlatformReferralStatus::Rejected, app(PlatformReferrals::class)->attribute($referrer, $this->codeOf($referrer))->status);
        $this->assertSame(ReferralRules::SELF_REFERRAL, $this->referralOf($referrer)->rejection_reason);
    }

    public function test_one_attribution_per_referee(): void
    {
        $this->enableProgram();
        $a = $this->advocate();
        $b = $this->advocate();
        $referee = $this->registerWith($this->codeOf($a));

        $this->assertNull(app(PlatformReferrals::class)->attribute($referee, $this->codeOf($b)));
        $this->assertSame(1, PlatformReferral::query()->where('referee_id', $referee->id)->count());
        $this->assertSame($a->id, $this->referralOf($referee)->referrer_id);

        $this->expectException(UniqueConstraintViolationException::class);
        PlatformReferral::query()->create([
            'referrer_id' => $b->id, 'referee_id' => $referee->id, 'code' => 'ABCDEFGH', 'status' => 'registered', 'registered_at' => now(),
        ]);
    }

    public function test_the_running_campaign_is_recorded(): void
    {
        Carbon::setTestNow('2026-12-12 10:00:00');
        $this->enableProgram();
        ReferralCampaign::query()->create(['name' => 'Old', 'starts_at' => now()->subMonths(2), 'ends_at' => now()->subMonth()]);
        $running = ReferralCampaign::query()->create(['name' => 'December', 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth()]);
        ReferralCampaign::query()->create(['name' => 'Paused', 'starts_at' => now()->subHour(), 'is_active' => false]);
        $referrer = $this->advocate();

        $referee = $this->registerWith($this->codeOf($referrer));
        $this->assertSame($running->id, $this->referralOf($referee)->referral_campaign_id);

        Carbon::setTestNow('2027-02-01 10:00:00');
        $later = $this->registerWith($this->codeOf($referrer));
        $this->assertNull($this->referralOf($later)->referral_campaign_id);
        Carbon::setTestNow();
    }
}
