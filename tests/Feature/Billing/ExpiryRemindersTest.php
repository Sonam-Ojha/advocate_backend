<?php

namespace Tests\Feature\Billing;

use App\Enums\PaymentStatus;
use App\Models\NotificationDelivery;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 11: expiry reminders 7, 3 and 1 days before, then the grace and read-only notices — each exactly once. */
class ExpiryRemindersTest extends TestCase
{
    use AuthTestHelpers, BillingTestHelpers, HearingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->enforceSubscriptions(trial: false);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<int, string> kinds delivered in the app, oldest first */
    private function kinds(User $user): array
    {
        return NotificationDelivery::query()->where('user_id', $user->id)->where('channel', 'in_app')
            ->where('category', 'subscription')->orderBy('id')->pluck('kind')->all();
    }

    private function sendDue(): void
    {
        $this->artisan('legalworkspace:send-subscription-reminders')->assertSuccessful();
    }

    public function test_reminders_go_out_seven_three_and_one_day_before_then_grace_and_read_only_notices(): void
    {
        $this->freezeNow('2026-12-01 09:00');
        $advocate = $this->practiceOwner(['preferred_locale' => 'hi']);
        $this->subscribe($advocate, null, Carbon::parse('2026-12-20 18:00', 'Asia/Kolkata'));

        $expected = [];
        $steps = [
            ['2026-12-12 09:00', null],                         // 8 days before: nothing
            ['2026-12-13 09:00', 'subscription.expiring'],      // 7 days
            ['2026-12-13 15:00', null],                         // the hourly run again: no second message
            ['2026-12-15 09:00', null],                         // 5 days
            ['2026-12-17 09:00', 'subscription.expiring'],      // 3 days
            ['2026-12-19 09:00', 'subscription.expiring'],      // 1 day
            ['2026-12-20 09:00', null],                         // the last day
            ['2026-12-20 19:00', 'subscription.grace_started'], // ended: grace until the 23rd
            ['2026-12-22 09:00', null],
            ['2026-12-23 19:00', 'subscription.read_only'],     // grace over
            ['2026-12-25 09:00', null],
        ];
        foreach ($steps as [$moment, $kind]) {
            $this->freezeNow($moment);
            $this->sendDue();
            if ($kind !== null) {
                $expected[] = $kind;
            }
            $this->assertSame($expected, $this->kinds($advocate), "at {$moment}");
        }

        // The messages carry plain values and are shown in the advocate's language.
        $days = NotificationDelivery::query()->where('user_id', $advocate->id)->where('channel', 'in_app')
            ->where('kind', 'subscription.expiring')->orderBy('id')->get()->map(fn ($d) => $d->params)->all();
        $this->assertSame([['days' => '7', 'date' => '20/12/2026'], ['days' => '3', 'date' => '20/12/2026'], ['days' => '1', 'date' => '20/12/2026']], $days);

        $list = $this->withHeaders($this->bearer($advocate))->withHeader('Accept-Language', 'hi')->getJson('/api/v1/account/notifications')->assertOk();
        $this->assertStringContainsString('केवल-पठन', (string) json_encode($list->json('data'), JSON_UNESCAPED_UNICODE));

        // After a renewal the next period gets its own reminders.
        $this->freezeNow('2026-12-26 09:00');
        $this->subscribe($advocate, null, Carbon::parse('2027-01-02 18:00', 'Asia/Kolkata'));
        $this->sendDue();
        $this->assertSame([...$expected, 'subscription.expiring'], $this->kinds($advocate));
    }

    public function test_trials_are_reminded_and_end_without_a_grace_period(): void
    {
        $this->freezeNow('2026-12-01 09:00');
        $advocate = $this->practiceOwner();
        $this->trial($advocate, Carbon::parse('2026-12-04 09:00', 'Asia/Kolkata'));

        $this->sendDue();
        $this->freezeNow('2026-12-03 10:00');
        $this->sendDue();
        $this->freezeNow('2026-12-04 10:00');
        $this->sendDue();
        $this->sendDue();

        $this->assertSame(['subscription.trial_expiring', 'subscription.trial_expiring', 'subscription.trial_ended'], $this->kinds($advocate));
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')
            ->assertJsonPath('data.subscription.status', 'expired')->assertJsonPath('data.subscription.grace_ends_at', null);
    }

    public function test_nothing_is_sent_while_enforcement_is_off_or_to_suspended_accounts(): void
    {
        $this->freezeNow('2026-12-10 09:00');
        $advocate = $this->practiceOwner();
        $suspended = $this->practiceOwner();
        $suspended->forceFill(['status' => 'suspended'])->save();
        $this->subscribe($advocate, null, now()->addDays(3));
        $this->subscribe($suspended, null, now()->addDays(3));

        config(['legalworkspace.subscriptions.enforcement' => false]);
        $this->sendDue();
        $this->assertSame([], $this->kinds($advocate));

        config(['legalworkspace.subscriptions.enforcement' => true]);
        $this->sendDue();
        $this->assertSame(['subscription.expiring'], $this->kinds($advocate));
        $this->assertSame([], $this->kinds($suspended));
    }

    public function test_unfinished_payments_are_closed_after_a_day(): void
    {
        $this->useMockGateway();
        $advocate = $this->practiceOwner();
        $old = $this->checkout($advocate, $this->billingPlan());
        Payment::query()->whereKey($old->id)->update(['created_at' => now()->subDays(2)]);
        $fresh = $this->checkout($advocate, $this->billingPlan());

        $this->sendDue();

        $this->assertSame([PaymentStatus::Failed, 'abandoned'], [$old->fresh()->status, $old->fresh()->failure_code]);
        $this->assertSame(PaymentStatus::Created, $fresh->fresh()->status);
        // No "payment failed" message for a payment that was simply never finished.
        $this->assertNotContains('subscription.payment_failed', $this->kinds($advocate));
    }
}
