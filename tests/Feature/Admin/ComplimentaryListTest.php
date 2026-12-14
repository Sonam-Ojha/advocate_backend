<?php

namespace Tests\Feature\Admin;

use App\Enums\ComplimentaryType;
use App\Models\ComplimentaryAccess;
use App\Models\NotificationDelivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 16: platform-wide complimentary access list, filters, figures, notifications and permissions. */
class ComplimentaryListTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Carbon::setTestNow('2026-12-12 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function grant(User $admin, User $advocate, array $data)
    {
        return $this->asAdmin($admin)->postJson("/api/v1/admin/billing/subscribers/{$advocate->uuid}/complimentary", $data);
    }

    /** @return list<string> */
    private function names(User $admin, string $query = ''): array
    {
        $items = $this->asAdmin($admin)->getJson('/api/v1/admin/complimentary'.($query !== '' ? '?'.$query : ''))->assertOk()->json('data.items');

        return array_map(fn (array $item) => $item['advocate']['name'], $items);
    }

    private function seedGrants(User $admin, User $other): void
    {
        $this->grant($admin, $this->practiceOwner(['name' => 'Lifetime Lata', 'email' => 'lata@example.test']), ['type' => 'lifetime', 'reason' => 'Advisor'])->assertCreated();
        $this->grant($admin, $this->practiceOwner(['name' => 'Week Vikram']), ['type' => 'temporary', 'expires_at' => '2026-12-16', 'reason' => 'Pilot'])->assertCreated();
        $this->grant($other, $this->practiceOwner(['name' => 'Month Meera', 'phone' => '+919800000111']), ['type' => 'temporary', 'expires_at' => '2027-01-05', 'reason' => 'Pilot'])->assertCreated();
        $this->grant($admin, $this->practiceOwner(['name' => 'Later Laxmi']), ['type' => 'temporary', 'expires_at' => '2027-06-30', 'reason' => 'Pilot'])->assertCreated();

        $revoked = $this->practiceOwner(['name' => 'Revoked Ravi']);
        $this->grant($admin, $revoked, ['type' => 'lifetime', 'reason' => 'Mistake'])->assertCreated();
        $this->asAdmin($admin)->deleteJson("/api/v1/admin/billing/subscribers/{$revoked->uuid}/complimentary", ['reason' => 'Granted by mistake'])->assertOk();

        // An older grant that ran out (history row).
        ComplimentaryAccess::query()->create([
            'user_id' => $this->practiceOwner(['name' => 'Expired Esha'])->id, 'type' => ComplimentaryType::Temporary,
            'starts_at' => now()->subMonths(3), 'expires_at' => now()->subMonth(), 'reason' => 'Old pilot', 'granted_by' => $admin->id,
        ]);
    }

    public function test_the_list_filters_by_status_type_expiry_search_and_granting_admin(): void
    {
        $admin = $this->ownerAdmin();
        $other = $this->adminWith(['complimentary.view', 'complimentary.create', 'complimentary.edit']);
        $this->seedGrants($admin, $other);

        $all = $this->names($admin);
        $this->assertCount(6, $all);
        $this->assertSame(['Week Vikram', 'Month Meera', 'Later Laxmi', 'Lifetime Lata'], $this->names($admin, 'status=active'));
        $this->assertSame(['Revoked Ravi'], $this->names($admin, 'status=revoked'));
        $this->assertSame(['Expired Esha'], $this->names($admin, 'status=expired'));
        $this->assertSame([], $this->names($admin, 'status=scheduled'));
        $this->assertSame(['Lifetime Lata', 'Revoked Ravi'], $this->names($admin, 'type=lifetime'));
        $this->assertSame(['Week Vikram'], $this->names($admin, 'expiring_within=7'));
        $this->assertSame(['Week Vikram', 'Month Meera'], $this->names($admin, 'expiring_within=30'));
        $this->assertSame(['Lifetime Lata'], $this->names($admin, 'search=LATA@example'));
        $this->assertSame(['Month Meera'], $this->names($admin, 'search=9800000111'));
        $this->assertSame([], $this->names($admin, 'search=%25'));
        $this->assertSame(['Month Meera'], $this->names($admin, "granted_by={$other->uuid}"));

        $row = collect($this->asAdmin($admin)->getJson('/api/v1/admin/complimentary?status=active&type=temporary')->json('data.items'))->firstWhere('advocate.name', 'Week Vikram');
        $this->assertSame('active', $row['status']);
        $this->assertSame(4, $row['days_left']);
        $this->assertSame($admin->uuid, $row['granted_by']['uuid']);
        $this->assertArrayNotHasKey('id', $row);
        $this->assertArrayNotHasKey('id', $row['advocate']);

        $this->asAdmin($admin)->getJson('/api/v1/admin/complimentary?status=paused')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->asAdmin($admin)->getJson('/api/v1/admin/complimentary?expiring_within=0')->assertUnprocessable();
    }

    public function test_stats_count_active_lifetime_and_expiring_access(): void
    {
        $admin = $this->ownerAdmin();
        $this->seedGrants($admin, $this->adminWith(['complimentary.view', 'complimentary.create']));

        $this->asAdmin($admin)->getJson('/api/v1/admin/complimentary/stats')->assertOk()->assertExactJson(['success' => true, 'data' => [
            'active' => 4, 'advocates' => 4, 'lifetime' => 1, 'temporary' => 3, 'expiring_7_days' => 1, 'expiring_30_days' => 2,
            'scheduled' => 0, 'expired' => 1, 'revoked' => 1,
        ]]);
    }

    public function test_the_advocate_is_notified_on_grant_change_revoke_and_reactivate(): void
    {
        $admin = $this->ownerAdmin();
        $advocate = $this->practiceOwner();
        $url = "/api/v1/admin/billing/subscribers/{$advocate->uuid}/complimentary";
        $kinds = fn () => NotificationDelivery::query()->where('user_id', $advocate->id)->where('channel', 'in_app')->orderBy('id')->pluck('kind')->all();

        $this->grant($admin, $advocate, ['type' => 'lifetime', 'reason' => 'Advisor'])->assertCreated();
        $this->asAdmin($admin)->patchJson($url, ['type' => 'temporary', 'expires_at' => '2027-03-31', 'reason' => 'Ends with the pilot'])->assertOk();
        // Back to lifetime: a new change, a new notice (the first lifetime notice does not swallow it).
        $this->asAdmin($admin)->patchJson($url, ['type' => 'lifetime', 'reason' => 'Permanent after all'])->assertOk();
        $access = ComplimentaryAccess::query()->sole()->uuid;
        $this->asAdmin($admin, reauth: false)->deleteJson($url, ['reason' => 'Left the programme'])->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($admin)->deleteJson($url, ['reason' => 'Left the programme'])->assertOk();
        $this->asAdmin($admin)->postJson("{$url}/{$access}/reactivate", ['reason' => 'Rejoined'])->assertCreated();

        $this->assertSame([
            'subscription.complimentary_lifetime', 'subscription.complimentary_temporary', 'subscription.complimentary_lifetime',
            'subscription.complimentary_revoked', 'subscription.complimentary_lifetime',
        ], $kinds());
    }

    public function test_permissions_and_web_only(): void
    {
        $viewer = $this->adminWith(['complimentary.view']);
        $support = $this->adminWith('support_admin');
        $advocate = $this->practiceOwner();

        $this->asAdmin($viewer)->getJson('/api/v1/admin/complimentary')->assertOk();
        $this->asAdmin($viewer)->getJson('/api/v1/admin/complimentary/stats')->assertOk();
        $this->grant($viewer, $advocate, ['type' => 'lifetime', 'reason' => 'Advisor'])->assertForbidden()->assertJsonPath('meta.permission', 'complimentary.create');
        $this->asAdmin($support)->getJson('/api/v1/admin/complimentary')->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/admin/complimentary')->assertForbidden()->assertJsonPath('code', 'admin_web_only');
    }
}
