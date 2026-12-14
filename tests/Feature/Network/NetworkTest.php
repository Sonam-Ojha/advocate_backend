<?php

namespace Tests\Feature\Network;

use App\Enums\ConnectionStatus;
use App\Enums\NotificationChannel;
use App\Enums\PlatformRole;
use App\Models\AdvocateConnection;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Services\Network\NetworkProfiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\DocumentTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\NetworkFinanceTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 13: advocate network — profiles with privacy controls, search and
 * filters, verification badges, connection requests and their limits.
 */
class NetworkTest extends TestCase
{
    use AuthTestHelpers, BillingTestHelpers, DocumentTestHelpers, HearingTestHelpers, NetworkFinanceTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->setUpDocuments();
        $this->freezeNow('2026-12-10 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_profile_is_private_until_the_advocate_lists_it(): void
    {
        $asha = $this->practiceOwner(['name' => 'Asha Verma']);
        $viewer = $this->practiceOwner();

        $this->withHeaders($this->bearer($asha))->getJson('/api/v1/network/profile')->assertOk()
            ->assertJsonPath('data.is_listed', false);
        $this->withHeaders($this->bearer($viewer))->getJson('/api/v1/network/advocates')->assertOk()
            ->assertJsonPath('data.items', []);
        $this->withHeaders($this->bearer($viewer))->getJson("/api/v1/network/advocates/{$asha->uuid}")->assertNotFound();

        // Listing needs a city, a state and a practice area.
        $this->withHeaders($this->bearer($asha))->patchJson('/api/v1/network/profile', ['is_listed' => true])
            ->assertStatus(422)->assertJsonValidationErrors('is_listed');
        $this->withHeaders($this->bearer($asha))->getJson('/api/v1/network/profile')->assertJsonPath('data.is_listed', false);

        $this->listProfile($asha, ['headline' => 'Civil and property matters', 'practicing_since' => 2012, 'courts' => ['Allahabad High Court']]);

        $this->withHeaders($this->bearer($viewer))->getJson('/api/v1/network/advocates')->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.name', 'Asha Verma')
            ->assertJsonPath('data.items.0.experience_years', 14)
            ->assertJsonPath('data.items.0.connection.state', 'none');
        $this->withHeaders($this->bearer($viewer))->getJson("/api/v1/network/advocates/{$asha->uuid}")->assertOk()
            ->assertJsonPath('data.headline', 'Civil and property matters');
    }

    public function test_search_filters_by_name_city_state_court_and_specialization(): void
    {
        $viewer = $this->practiceOwner();
        $asha = $this->practiceOwner(['name' => 'Asha Verma']);
        $ravi = $this->practiceOwner(['name' => 'Ravi Menon']);
        $this->listProfile($asha, ['city' => 'Lucknow', 'state' => 'Uttar Pradesh', 'practice_areas' => ['civil', 'family'], 'courts' => ['Allahabad High Court']]);
        $this->listProfile($ravi, ['city' => 'Kochi', 'state' => 'Kerala', 'practice_areas' => ['criminal'], 'courts' => ['Kerala High Court'], 'availability' => 'unavailable']);
        $this->listProfile($viewer);

        $names = fn (string $query) => $this->withHeaders($this->bearer($viewer))->getJson('/api/v1/network/advocates?'.$query)
            ->assertOk()->json('data.items.*.name');

        // The reader is never in their own results.
        $this->assertEqualsCanonicalizing(['Asha Verma', 'Ravi Menon'], $names(''));
        $this->assertSame(['Ravi Menon'], $names('q=menon'));
        $this->assertSame(['Asha Verma'], $names('city=lucknow'));
        $this->assertSame(['Ravi Menon'], $names('state=Kerala'));
        $this->assertSame(['Asha Verma'], $names('court=allahabad'));
        $this->assertSame(['Ravi Menon'], $names('practice_area=criminal'));
        $this->assertSame(['Asha Verma'], $names('practice_area=family&city=Lucknow'));
        $this->assertSame(['Asha Verma'], $names('availability=available'));
        $this->assertSame([], $names('practice_area=revenue'));
        $this->withHeaders($this->bearer($viewer))->getJson('/api/v1/network/advocates?practice_area=nonsense')->assertStatus(422);
    }

    public function test_only_verified_advocates_carry_the_verification_badge(): void
    {
        $viewer = $this->practiceOwner();
        $verified = $this->practiceOwner(['name' => 'Verified Advocate']);
        $plain = $this->practiceOwner(['name' => 'Plain Advocate']);
        $this->listProfile($verified);
        $this->listProfile($plain);
        $this->markVerified($verified);

        $cards = collect($this->withHeaders($this->bearer($viewer))->getJson('/api/v1/network/advocates')->assertOk()->json('data.items'))->keyBy('name');
        $this->assertTrue($cards['Verified Advocate']['verification']['verified']);
        $this->assertSame('verified', $cards['Verified Advocate']['verification']['status']);
        $this->assertFalse($cards['Plain Advocate']['verification']['verified']);
        $this->assertSame('unverified', $cards['Plain Advocate']['verification']['status']);

        $this->assertSame(['Verified Advocate'], $this->withHeaders($this->bearer($viewer))
            ->getJson('/api/v1/network/advocates?verified=1')->assertOk()->json('data.items.*.name'));

        // An advocate cannot mark themselves verified through the network profile.
        $this->withHeaders($this->bearer($plain))->patchJson('/api/v1/network/profile', ['verification_status' => 'verified', 'verified' => true])->assertOk();
        $this->withHeaders($this->bearer($viewer))->getJson("/api/v1/network/advocates/{$plain->uuid}")->assertOk()
            ->assertJsonPath('data.verification.verified', false);
    }

    public function test_contact_details_follow_the_privacy_controls(): void
    {
        $asha = $this->practiceOwner(['name' => 'Asha Verma']);
        $stranger = $this->practiceOwner();
        $friend = $this->practiceOwner();
        $this->listProfile($asha, [
            'contact_phone' => '+91 522 4000000', 'contact_email' => 'office@example.test',
            'phone_visibility' => 'connections', 'email_visibility' => 'network',
        ]);
        $this->listProfile($friend);
        $this->connect($friend, $asha);

        $this->withHeaders($this->bearer($stranger))->getJson("/api/v1/network/advocates/{$asha->uuid}")->assertOk()
            ->assertJsonPath('data.contact.phone', null)
            ->assertJsonPath('data.contact.email', 'office@example.test');
        $this->withHeaders($this->bearer($friend))->getJson("/api/v1/network/advocates/{$asha->uuid}")->assertOk()
            ->assertJsonPath('data.contact.phone', '+91 522 4000000')
            ->assertJsonPath('data.connection.state', 'connected');

        $this->withHeaders($this->bearer($asha))->patchJson('/api/v1/network/profile', ['phone_visibility' => 'hidden', 'email_visibility' => 'hidden'])->assertOk();
        $body = $this->withHeaders($this->bearer($friend))->getJson("/api/v1/network/advocates/{$asha->uuid}")->assertOk()
            ->assertJsonPath('data.contact.phone', null)->assertJsonPath('data.contact.email', null)->getContent();
        // The account's own sign-in phone and email are never part of a profile.
        $this->assertStringNotContainsString((string) $asha->email, $body);
        $this->assertStringNotContainsString('"id":', $body);
    }

    public function test_profile_photo_is_validated_and_streamed_only_to_those_who_may_see_the_profile(): void
    {
        $asha = $this->practiceOwner();
        $viewer = $this->practiceOwner();

        $this->withHeaders($this->bearer($asha))->post('/api/v1/network/profile/photo', ['photo' => $this->pdfFile()], ['Accept' => 'application/json'])
            ->assertStatus(422);
        $this->withHeaders($this->bearer($asha))->post('/api/v1/network/profile/photo', ['photo' => $this->pngFile()], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.has_photo', true);

        // Not listed yet: nobody else can fetch the photo.
        $this->withHeaders($this->bearer($viewer))->get("/api/v1/network/advocates/{$asha->uuid}/photo")->assertNotFound();
        $this->listProfile($asha);
        $response = $this->withHeaders($this->bearer($viewer))->get("/api/v1/network/advocates/{$asha->uuid}/photo")->assertOk();
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $this->withHeaders($this->bearer($asha))->deleteJson('/api/v1/network/profile/photo')->assertOk()->assertJsonPath('data.has_photo', false);
        $this->withHeaders($this->bearer($viewer))->get("/api/v1/network/advocates/{$asha->uuid}/photo")->assertNotFound();
    }

    public function test_connection_request_accept_and_remove(): void
    {
        $asha = $this->practiceOwner(['name' => 'Asha Verma']);
        $ravi = $this->practiceOwner(['name' => 'Ravi Menon']);
        $this->listProfile($ravi);

        $uuid = $this->withHeaders($this->bearer($asha))->postJson('/api/v1/network/connections', ['advocate' => $ravi->uuid, 'message' => 'We met at the bar association.'])
            ->assertCreated()->assertJsonPath('data.advocate.connection.state', 'pending_sent')->json('data.uuid');

        // Sending the same request again changes nothing: one row, one notification.
        $this->withHeaders($this->bearer($asha))->postJson('/api/v1/network/connections', ['advocate' => $ravi->uuid])
            ->assertOk()->assertJsonPath('data.uuid', $uuid);
        $this->assertSame(1, AdvocateConnection::query()->count());
        $this->assertSame(1, NotificationDelivery::query()->where('user_id', $ravi->id)->where('channel', NotificationChannel::InApp->value)
            ->where('kind', 'network.connection_request')->count());

        $this->withHeaders($this->bearer($ravi))->getJson('/api/v1/network/connections?box=received')->assertOk()
            ->assertJsonPath('data.items.0.advocate.name', 'Asha Verma')
            ->assertJsonPath('data.items.0.message', 'We met at the bar association.')
            ->assertJsonPath('data.counts.received', 1);
        // Only the advocate who was asked can accept.
        $this->withHeaders($this->bearer($asha))->postJson("/api/v1/network/connections/{$uuid}/accept")->assertNotFound();
        $this->withHeaders($this->bearer($this->practiceOwner()))->postJson("/api/v1/network/connections/{$uuid}/accept")->assertNotFound();

        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/network/connections/{$uuid}/accept")->assertOk()
            ->assertJsonPath('data.advocate.connection.state', 'connected');
        $this->assertSame(1, NotificationDelivery::query()->where('user_id', $asha->id)->where('kind', 'network.connection_accepted')
            ->where('channel', NotificationChannel::InApp->value)->count());
        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/network/connections/{$uuid}/accept")->assertStatus(409)
            ->assertJsonPath('code', 'connection_not_open');

        foreach ([[$asha, 'Ravi Menon'], [$ravi, 'Asha Verma']] as [$reader, $other]) {
            $this->withHeaders($this->bearer($reader))->getJson('/api/v1/network/connections')->assertOk()
                ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.advocate.name', $other);
        }
        $this->withHeaders($this->bearer($asha))->postJson('/api/v1/network/connections', ['advocate' => $ravi->uuid])
            ->assertStatus(409)->assertJsonPath('code', 'already_connected');

        // Either side may remove the connection; afterwards they can connect again.
        $this->withHeaders($this->bearer($asha))->deleteJson("/api/v1/network/connections/{$uuid}")->assertOk();
        $this->assertSame(ConnectionStatus::Removed, $this->connectionBetween($asha, $ravi)->status);
        $this->withHeaders($this->bearer($ravi))->getJson('/api/v1/network/connections')->assertOk()->assertJsonPath('data.items', []);
        $this->listProfile($asha);
        $this->withHeaders($this->bearer($ravi))->postJson('/api/v1/network/connections', ['advocate' => $asha->uuid])->assertCreated();
        $this->assertSame(1, AdvocateConnection::query()->count());
    }

    public function test_a_declined_request_cannot_be_repeated_at_once_and_a_crossed_request_is_not_duplicated(): void
    {
        $asha = $this->practiceOwner();
        $ravi = $this->practiceOwner();
        $this->listProfile($asha);
        $this->listProfile($ravi);

        $uuid = $this->withHeaders($this->bearer($asha))->postJson('/api/v1/network/connections', ['advocate' => $ravi->uuid])->assertCreated()->json('data.uuid');
        // Ravi asking Asha while her request waits does not create a second row.
        $this->withHeaders($this->bearer($ravi))->postJson('/api/v1/network/connections', ['advocate' => $asha->uuid])
            ->assertStatus(409)->assertJsonPath('code', 'connection_request_waiting');

        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/network/connections/{$uuid}/reject")->assertOk();
        $this->withHeaders($this->bearer($asha))->postJson('/api/v1/network/connections', ['advocate' => $ravi->uuid])
            ->assertStatus(409)->assertJsonPath('code', 'connection_request_cooldown');
        // The advocate who declined may still reach out themselves.
        $this->withHeaders($this->bearer($ravi))->postJson('/api/v1/network/connections', ['advocate' => $asha->uuid])->assertCreated();

        $this->travel(31)->days();
        $this->assertSame(1, AdvocateConnection::query()->count());
    }

    public function test_request_rules_self_unlisted_clients_and_the_daily_limit(): void
    {
        config(['legalworkspace.network.daily_requests' => 2]);
        $asha = $this->practiceOwner();
        $unlisted = $this->practiceOwner();
        $client = $this->makeUser(PlatformRole::Client);

        $this->withHeaders($this->bearer($asha))->postJson('/api/v1/network/connections', ['advocate' => $asha->uuid])
            ->assertStatus(422)->assertJsonPath('code', 'connection_self');
        // An advocate who is not in the directory, and an account that is not an advocate, look the same: not found.
        $this->withHeaders($this->bearer($asha))->postJson('/api/v1/network/connections', ['advocate' => $unlisted->uuid])->assertNotFound();
        $this->withHeaders($this->bearer($asha))->postJson('/api/v1/network/connections', ['advocate' => $client->uuid])->assertNotFound();

        foreach (range(1, 2) as $n) {
            $other = $this->practiceOwner();
            $this->listProfile($other);
            $this->withHeaders($this->bearer($asha))->postJson('/api/v1/network/connections', ['advocate' => $other->uuid])->assertCreated();
        }
        $third = $this->practiceOwner();
        $this->listProfile($third);
        $this->withHeaders($this->bearer($asha))->postJson('/api/v1/network/connections', ['advocate' => $third->uuid])
            ->assertStatus(429)->assertJsonPath('code', 'connection_request_limit');
    }

    public function test_the_network_is_for_advocates_only_and_can_be_switched_off(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->makeUser(PlatformRole::Client);

        $this->getJson('/api/v1/network/advocates')->assertUnauthorized();
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/network/advocates')->assertForbidden();
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/referrals')->assertForbidden();

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/network')->assertOk()
            ->assertJsonPath('data.profile.is_listed', false)
            ->assertJsonPath('data.connections.connections', 0);

        config(['legalworkspace.features.network' => false]);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/network')->assertNotFound()->assertJsonPath('code', 'feature_disabled');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/referrals')->assertNotFound();
    }

    public function test_subscription_rules_apply_to_the_network(): void
    {
        $this->enforceSubscriptions();
        $asha = $this->practiceOwner();
        $ravi = $this->practiceOwner();
        $basic = $this->billingPlan(['features' => []]);
        $this->subscribe($asha, $basic);
        $this->subscribe($ravi);
        $this->listProfile($ravi);

        // A plan without the networking feature: searching and editing one's profile work, connecting does not.
        $this->listProfile($asha);
        $this->withHeaders($this->bearer($asha))->getJson('/api/v1/network/advocates')->assertOk();
        $this->withHeaders($this->bearer($asha))->postJson('/api/v1/network/connections', ['advocate' => $ravi->uuid])
            ->assertStatus(402)->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('meta.feature', 'networking');

        // Ravi's plan has it. When Asha's subscription has ended she can still decline, but not accept.
        $uuid = $this->withHeaders($this->bearer($ravi))->postJson('/api/v1/network/connections', ['advocate' => $asha->uuid])->assertCreated()->json('data.uuid');
        $expired = $this->practiceOwner();
        $this->trial($expired, now()->subDays(30));
        $this->listProfileDirectly($expired);
        $second = $this->withHeaders($this->bearer($ravi))->postJson('/api/v1/network/connections', ['advocate' => $expired->uuid])->assertCreated()->json('data.uuid');
        $this->withHeaders($this->bearer($expired))->postJson("/api/v1/network/connections/{$second}/accept")
            ->assertStatus(402)->assertJsonPath('code', 'subscription_read_only');
        $this->withHeaders($this->bearer($expired))->getJson('/api/v1/network/connections?box=received')->assertOk()->assertJsonCount(1, 'data.items');
        $this->withHeaders($this->bearer($expired))->postJson("/api/v1/network/connections/{$second}/reject")->assertOk();

        $this->withHeaders($this->bearer($asha))->postJson("/api/v1/network/connections/{$uuid}/accept")
            ->assertStatus(402)->assertJsonPath('code', 'feature_not_in_plan');
    }

    public function test_complimentary_access_includes_the_network(): void
    {
        $this->enforceSubscriptions(trial: false);
        $asha = $this->practiceOwner();
        $ravi = $this->practiceOwner();
        $admin = $this->superAdmin();
        foreach ([$asha, $ravi] as $advocate) {
            $this->withHeaders($this->bearer($admin))->postJson("/api/v1/admin/billing/subscribers/{$advocate->uuid}/complimentary", [
                'type' => 'lifetime', 'reason' => 'Founding member',
            ])->assertSuccessful();
        }
        $this->listProfile($ravi);

        $this->connect($asha, $ravi);
        $this->withHeaders($this->bearer($asha))->getJson('/api/v1/network/connections')->assertOk()->assertJsonCount(1, 'data.items');
    }

    /** A listed profile for an advocate whose subscription does not allow writes. */
    private function listProfileDirectly(User $advocate): void
    {
        $profile = app(NetworkProfiles::class)->for($advocate);
        $profile->forceFill(['is_listed' => true, 'city' => 'Pune', 'state' => 'Maharashtra', 'city_key' => 'pune', 'state_key' => 'maharashtra'])->save();
    }
}
