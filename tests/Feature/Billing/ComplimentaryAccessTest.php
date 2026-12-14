<?php

namespace Tests\Feature\Billing;

use App\Enums\BillingAuditType;
use App\Enums\PlanFeature;
use App\Models\BillingAudit;
use App\Models\ComplimentaryAccess;
use App\Models\NotificationDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 11: complimentary access — lifetime and temporary, grant, set the expiry, revoke, reactivate, history and audit. */
class ComplimentaryAccessTest extends TestCase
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

    private function url(string $uuid, string $suffix = 'complimentary'): string
    {
        return "/api/v1/admin/billing/subscribers/{$uuid}/{$suffix}";
    }

    public function test_lifetime_access_gives_every_premium_feature_without_any_subscription(): void
    {
        $admin = $this->superAdmin();
        $advocate = $this->practiceOwner();
        // An expired plan with no premium features and tight limits must not matter.
        $this->subscribe($advocate, $this->billingPlan(['features' => [], 'limits' => ['clients' => 0]]), now()->subMonth());

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')->assertJsonPath('data.subscription.mode', 'read_only');

        $this->withHeaders($this->bearer($admin))->postJson($this->url($advocate->uuid), ['type' => 'lifetime', 'reason' => 'Founding member of the bar association pilot'])
            ->assertCreated()
            ->assertJsonPath('data.access.status', 'complimentary')
            ->assertJsonPath('data.access.complimentary.type', 'lifetime')
            ->assertJsonPath('data.complimentary.0.reason', 'Founding member of the bar association pilot')
            ->assertJsonPath('data.complimentary.0.granted_by.uuid', $admin->uuid);

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/subscription')->assertOk()
            ->assertJsonPath('data.access.mode', 'full')
            ->assertJsonPath('data.access.status', 'complimentary')
            ->assertJsonPath('data.access.features', PlanFeature::values())
            ->assertJsonPath('data.access.limits.clients', null)
            ->assertJsonPath('data.access.ends_at', null)
            ->assertJsonPath('data.access.renewal_due', false);
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/clients', ['name' => 'Asha Verma', 'type' => 'individual', 'preferred_locale' => 'en'])->assertCreated();
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/chambers', ['name' => 'Verma Chambers'])->assertCreated();

        // The advocate is told; years later the access is still valid.
        $this->assertSame(1, NotificationDelivery::query()->where('user_id', $advocate->id)->where('channel', 'in_app')->where('kind', 'subscription.complimentary_lifetime')->count());
        Carbon::setTestNow(now()->addYears(5));
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')->assertJsonPath('data.subscription.status', 'complimentary');
    }

    public function test_temporary_access_ends_on_its_date_and_can_be_extended(): void
    {
        $this->freezeNow('2026-12-10 10:00');
        $admin = $this->superAdmin();
        $advocate = $this->practiceOwner();

        $this->withHeaders($this->bearer($admin))->postJson($this->url($advocate->uuid), ['type' => 'temporary', 'reason' => 'Pilot'])
            ->assertStatus(422)->assertJsonValidationErrors('expires_at');
        $this->withHeaders($this->bearer($admin))->postJson($this->url($advocate->uuid), ['type' => 'temporary', 'expires_at' => '2026-12-09', 'reason' => 'Pilot'])
            ->assertStatus(422)->assertJsonValidationErrors('expires_at');
        $this->withHeaders($this->bearer($admin))->postJson($this->url($advocate->uuid), ['type' => 'temporary', 'expires_at' => '2026-12-31'])
            ->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->withHeaders($this->bearer($admin))->postJson($this->url($advocate->uuid), ['type' => 'temporary', 'expires_at' => '2026-12-31', 'reason' => 'Three-week pilot'])
            ->assertCreated()->assertJsonPath('data.access.days_left', 21);
        // Valid until the end of that day in the billing timezone.
        $this->assertSame('2026-12-31 23:59', ComplimentaryAccess::query()->sole()->expires_at->setTimezone('Asia/Kolkata')->format('Y-m-d H:i'));

        // A second grant is refused: extend or revoke instead.
        $this->withHeaders($this->bearer($admin))->postJson($this->url($advocate->uuid), ['type' => 'lifetime', 'reason' => 'Again'])
            ->assertStatus(422)->assertJsonPath('code', 'complimentary_exists');

        // The same date again changes nothing and is refused; a later date extends.
        $this->withHeaders($this->bearer($admin))->patchJson($this->url($advocate->uuid), ['type' => 'temporary', 'expires_at' => '2026-12-31', 'reason' => 'Same date'])
            ->assertStatus(422)->assertJsonValidationErrors('expires_at');
        $this->withHeaders($this->bearer($admin))->patchJson($this->url($advocate->uuid), ['type' => 'temporary', 'expires_at' => '2027-01-31', 'reason' => 'Pilot extended by a month'])
            ->assertOk()->assertJsonPath('message', 'Complimentary access extended.')->assertJsonPath('data.access.status', 'complimentary');

        $this->freezeNow('2027-01-20 10:00');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')->assertJsonPath('data.subscription.mode', 'full');

        $this->freezeNow('2027-02-01 00:30');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')
            ->assertJsonPath('data.subscription.status', 'none')->assertJsonPath('data.subscription.mode', 'read_only');
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/clients', ['name' => 'Asha Verma', 'type' => 'individual', 'preferred_locale' => 'en'])
            ->assertStatus(402);

        // Temporary access can also be turned into lifetime access.
        $this->freezeNow('2026-12-15 10:00');
        $this->withHeaders($this->bearer($admin))->patchJson($this->url($advocate->uuid), ['type' => 'lifetime', 'reason' => 'Made permanent'])
            ->assertOk()->assertJsonPath('data.access.complimentary.type', 'lifetime')->assertJsonPath('data.access.ends_at', null);
    }

    public function test_the_expiry_date_can_be_set_earlier_and_lifetime_access_can_be_given_an_end(): void
    {
        $this->freezeNow('2026-12-10 10:00');
        $admin = $this->superAdmin();
        $advocate = $this->practiceOwner();
        $this->withHeaders($this->bearer($admin))->postJson($this->url($advocate->uuid), ['type' => 'temporary', 'expires_at' => '2026-12-31', 'reason' => 'Three-week pilot'])->assertCreated();

        // An earlier date is a change, not an extension; it cannot be in the past and needs a reason.
        $this->withHeaders($this->bearer($admin))->patchJson($this->url($advocate->uuid), ['type' => 'temporary', 'expires_at' => '2026-12-09', 'reason' => 'Yesterday'])
            ->assertStatus(422)->assertJsonValidationErrors('expires_at');
        $this->withHeaders($this->bearer($admin))->patchJson($this->url($advocate->uuid), ['type' => 'temporary', 'expires_at' => '2026-12-15'])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->withHeaders($this->bearer($admin))->patchJson($this->url($advocate->uuid), ['type' => 'temporary', 'expires_at' => '2026-12-15', 'reason' => 'Pilot cut short'])
            ->assertOk()->assertJsonPath('message', 'Complimentary access updated.')
            ->assertJsonPath('data.access.days_left', 5)->assertJsonCount(1, 'data.complimentary');

        $entry = BillingAudit::query()->where('type', BillingAuditType::ComplimentaryChanged)->sole();
        $this->assertSame('Pilot cut short', $entry->properties['reason']);
        $this->assertSame('2026-12-31', Carbon::parse($entry->properties['previous_expires_at'])->setTimezone('Asia/Kolkata')->toDateString());
        $this->assertSame('2026-12-15', Carbon::parse($entry->properties['expires_at'])->setTimezone('Asia/Kolkata')->toDateString());
        $this->assertSame(0, BillingAudit::query()->where('type', BillingAuditType::ComplimentaryExtended)->count());

        // The new date applies: the day after it the advocate is read-only.
        $this->freezeNow('2026-12-16 00:30');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')
            ->assertJsonPath('data.subscription.status', 'none')->assertJsonPath('data.subscription.mode', 'read_only');

        // Lifetime access can be given an end date; lifetime → lifetime changes nothing.
        $this->freezeNow('2026-12-10 10:00');
        $lifetime = $this->practiceOwner();
        $this->withHeaders($this->bearer($admin))->postJson($this->url($lifetime->uuid), ['type' => 'lifetime', 'reason' => 'Goodwill'])->assertCreated();
        $this->withHeaders($this->bearer($admin))->patchJson($this->url($lifetime->uuid), ['type' => 'lifetime', 'reason' => 'Again'])
            ->assertStatus(422)->assertJsonValidationErrors('type');
        $this->withHeaders($this->bearer($admin))->patchJson($this->url($lifetime->uuid), ['type' => 'temporary', 'expires_at' => '2027-03-31', 'reason' => 'Goodwill year is over in March'])
            ->assertOk()->assertJsonPath('message', 'Complimentary access updated.')
            ->assertJsonPath('data.access.complimentary.type', 'temporary')->assertJsonPath('data.complimentary.0.type', 'temporary');
        $this->assertSame('2027-03-31 23:59', ComplimentaryAccess::query()->where('user_id', $lifetime->id)->sole()->expires_at->setTimezone('Asia/Kolkata')->format('Y-m-d H:i'));
        $this->assertSame(1, NotificationDelivery::query()->where('user_id', $lifetime->id)->where('channel', 'in_app')->where('kind', 'subscription.complimentary_temporary')->count());
    }

    public function test_revoked_access_can_be_reactivated_and_both_rows_stay_in_the_history(): void
    {
        $this->freezeNow('2026-12-10 10:00');
        $admin = $this->superAdmin();
        $advocate = $this->practiceOwner();
        $other = $this->practiceOwner();
        $client = ['name' => 'Asha Verma', 'type' => 'individual', 'preferred_locale' => 'en'];
        $reactivate = fn (string $user, string $access) => $this->url($user, "complimentary/{$access}/reactivate");

        $current = $this->withHeaders($this->bearer($admin))->postJson($this->url($advocate->uuid), ['type' => 'lifetime', 'reason' => 'Goodwill'])
            ->assertCreated()->json('data.complimentary.0.uuid');
        // Only revoked access can be reactivated.
        $this->withHeaders($this->bearer($admin))->postJson($reactivate($advocate->uuid, $current), ['reason' => 'Not revoked yet'])
            ->assertStatus(422)->assertJsonPath('code', 'not_revoked');

        $this->withHeaders($this->bearer($admin))->deleteJson($this->url($advocate->uuid), ['reason' => 'Granted by mistake'])
            ->assertOk()->assertJsonPath('data.complimentary.0.revoked', true);
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/clients', $client)->assertStatus(402);

        // A reason is required; the access belongs to this advocate only; advocates cannot do it.
        $this->withHeaders($this->bearer($admin))->postJson($reactivate($advocate->uuid, $current), [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->withHeaders($this->bearer($admin))->postJson($reactivate($other->uuid, $current), ['reason' => 'Wrong advocate'])->assertStatus(404);
        $this->withHeaders($this->bearer($advocate))->postJson($reactivate($advocate->uuid, $current), ['reason' => 'Self service'])->assertStatus(403);

        $this->withHeaders($this->bearer($admin))->postJson($reactivate($advocate->uuid, $current), ['reason' => 'Revoked in error'])
            ->assertCreated()->assertJsonPath('message', 'Complimentary access reactivated.')
            ->assertJsonPath('data.access.status', 'complimentary')->assertJsonPath('data.access.complimentary.type', 'lifetime')
            ->assertJsonCount(2, 'data.complimentary')
            ->assertJsonPath('data.complimentary.0.current', true)->assertJsonPath('data.complimentary.0.reason', 'Revoked in error')
            ->assertJsonPath('data.complimentary.1.uuid', $current)->assertJsonPath('data.complimentary.1.revoked', true)
            ->assertJsonPath('data.complimentary.1.revoke_reason', 'Granted by mistake');
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/clients', $client)->assertCreated();

        $types = BillingAudit::query()->where('user_id', $advocate->id)->orderBy('id')->get()->map(fn (BillingAudit $a) => $a->type)->all();
        $this->assertSame([BillingAuditType::ComplimentaryGranted, BillingAuditType::ComplimentaryRevoked, BillingAuditType::ComplimentaryReactivated], $types);
        $entry = BillingAudit::query()->where('type', BillingAuditType::ComplimentaryReactivated)->sole();
        $this->assertSame($admin->id, $entry->actor_id);
        $this->assertSame(['type' => 'lifetime', 'reason' => 'Revoked in error'], ['type' => $entry->properties['type'], 'reason' => $entry->properties['reason']]);
        $this->assertNotNull($entry->properties['revoked_at']);

        // While access is valid there is nothing to reactivate.
        $this->withHeaders($this->bearer($admin))->postJson($reactivate($advocate->uuid, $current), ['reason' => 'Twice'])
            ->assertStatus(422)->assertJsonPath('code', 'complimentary_exists');

        // Temporary access comes back with its own date while that date is ahead…
        $temporary = $this->withHeaders($this->bearer($admin))->postJson($this->url($other->uuid), ['type' => 'temporary', 'expires_at' => '2026-12-20', 'reason' => 'Pilot'])
            ->assertCreated()->json('data.complimentary.0.uuid');
        $this->withHeaders($this->bearer($admin))->deleteJson($this->url($other->uuid), ['reason' => 'Paused'])->assertOk();
        $this->withHeaders($this->bearer($admin))->postJson($reactivate($other->uuid, $temporary), ['reason' => 'Pilot resumed'])
            ->assertCreated()->assertJsonPath('data.access.complimentary.type', 'temporary')->assertJsonPath('data.access.days_left', 10);
        $this->withHeaders($this->bearer($admin))->deleteJson($this->url($other->uuid), ['reason' => 'Paused again'])->assertOk();

        // …and needs a new date once that date has passed; it can also come back as lifetime access.
        $this->freezeNow('2026-12-25 10:00');
        $this->withHeaders($this->bearer($admin))->postJson($reactivate($other->uuid, $temporary), ['reason' => 'Too late'])
            ->assertStatus(422)->assertJsonValidationErrors('expires_at');
        $this->withHeaders($this->bearer($admin))->postJson($reactivate($other->uuid, $temporary), ['expires_at' => '2027-01-15', 'reason' => 'Second pilot'])
            ->assertCreated()->assertJsonPath('data.access.complimentary.type', 'temporary')->assertJsonPath('data.access.days_left', 21);
        $this->withHeaders($this->bearer($admin))->deleteJson($this->url($other->uuid), ['reason' => 'Pilot over'])->assertOk();
        $this->withHeaders($this->bearer($admin))->postJson($reactivate($other->uuid, $temporary), ['type' => 'lifetime', 'reason' => 'Made permanent'])
            ->assertCreated()->assertJsonPath('data.access.complimentary.type', 'lifetime')->assertJsonCount(4, 'data.complimentary');
    }

    public function test_revoking_takes_effect_immediately_and_history_and_audit_are_kept(): void
    {
        $admin = $this->superAdmin();
        $advocate = $this->practiceOwner();
        $client = ['name' => 'Asha Verma', 'type' => 'individual', 'preferred_locale' => 'en'];

        $this->withHeaders($this->bearer($admin))->deleteJson($this->url($advocate->uuid), ['reason' => 'Nothing to revoke'])
            ->assertStatus(422)->assertJsonPath('code', 'no_complimentary');

        $this->withHeaders($this->bearer($admin))->postJson($this->url($advocate->uuid), ['type' => 'lifetime', 'reason' => 'Goodwill'])->assertCreated();
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/clients', $client)->assertCreated();

        $this->withHeaders($this->bearer($admin))->deleteJson($this->url($advocate->uuid), [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->withHeaders($this->bearer($admin))->deleteJson($this->url($advocate->uuid), ['reason' => 'Granted by mistake'])
            ->assertOk()
            ->assertJsonPath('data.access.status', 'none')->assertJsonPath('data.access.mode', 'read_only')
            ->assertJsonPath('data.complimentary.0.current', false)
            ->assertJsonPath('data.complimentary.0.revoke_reason', 'Granted by mistake')
            ->assertJsonPath('data.complimentary.0.revoked_by.uuid', $admin->uuid);

        // The very next request of the advocate is refused; the client created earlier is still there.
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/clients', [...$client, 'name' => 'Second'])->assertStatus(402);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/clients')->assertOk()->assertJsonPath('data.pagination.total', 1);

        // Granting again adds a new history row; the old one stays.
        $this->withHeaders($this->bearer($admin))->postJson($this->url($advocate->uuid), ['type' => 'temporary', 'expires_at' => now()->addMonth()->toDateString(), 'reason' => 'Second chance'])
            ->assertCreated()->assertJsonCount(2, 'data.complimentary');

        $types = BillingAudit::query()->where('user_id', $advocate->id)->orderBy('id')->get()->map(fn (BillingAudit $a) => $a->type)->all();
        $this->assertSame([BillingAuditType::ComplimentaryGranted, BillingAuditType::ComplimentaryRevoked, BillingAuditType::ComplimentaryGranted], $types);
        $entry = BillingAudit::query()->where('type', BillingAuditType::ComplimentaryRevoked)->sole();
        $this->assertSame($admin->id, $entry->actor_id);
        $this->assertSame('Granted by mistake', $entry->properties['reason']);

        $this->withHeaders($this->bearer($admin))->getJson('/api/v1/admin/billing/audit?type=complimentary_revoked')
            ->assertOk()->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.user.uuid', $advocate->uuid)->assertJsonPath('data.items.0.actor.uuid', $admin->uuid);
    }

    public function test_complimentary_users_get_no_payment_reminders_while_their_access_is_valid(): void
    {
        $this->freezeNow('2026-12-10 10:00');
        $admin = $this->superAdmin();
        $paying = $this->practiceOwner();
        $free = $this->practiceOwner();
        $plan = $this->billingPlan();
        // Both subscriptions end in exactly three days.
        $this->subscribe($paying, $plan, now()->addDays(3));
        $this->subscribe($free, $plan, now()->addDays(3));
        $this->withHeaders($this->bearer($admin))->postJson($this->url($free->uuid), ['type' => 'temporary', 'expires_at' => '2026-12-20', 'reason' => 'Pilot'])->assertCreated();

        $this->artisan('legalworkspace:send-subscription-reminders')->assertSuccessful();

        $reminders = fn ($user) => NotificationDelivery::query()->where('user_id', $user->id)->where('channel', 'in_app')->where('kind', 'subscription.expiring')->count();
        $this->assertSame(1, $reminders($paying));
        $this->assertSame(0, $reminders($free));

        // Once the complimentary access has ended, reminders and notices apply again.
        $this->freezeNow('2026-12-21 10:00');
        $this->artisan('legalworkspace:send-subscription-reminders')->assertSuccessful();
        $this->assertSame(1, NotificationDelivery::query()->where('user_id', $free->id)->where('channel', 'in_app')->where('kind', 'subscription.read_only')->count());
    }

    public function test_only_the_super_admin_manages_complimentary_access_and_only_for_advocates(): void
    {
        $admin = $this->superAdmin();
        $advocate = $this->practiceOwner();
        $other = $this->practiceOwner();
        [, $clientUser] = $this->portalClient($advocate);

        $this->withHeaders($this->bearer($other))->postJson($this->url($advocate->uuid), ['type' => 'lifetime', 'reason' => 'Self service'])->assertStatus(403);
        $this->withHeaders($this->bearer($advocate))->postJson($this->url($advocate->uuid), ['type' => 'lifetime', 'reason' => 'Self service'])->assertStatus(403);
        $this->withHeaders($this->bearer($admin))->postJson($this->url($clientUser->uuid), ['type' => 'lifetime', 'reason' => 'Not an advocate'])->assertStatus(404);
        $this->withHeaders($this->bearer($admin))->postJson($this->url($admin->uuid), ['type' => 'lifetime', 'reason' => 'Not an advocate'])->assertStatus(404);

        $this->assertSame(0, ComplimentaryAccess::query()->count());
    }
}
