<?php

namespace Tests\Feature\Account;

use App\Enums\PlatformRole;
use App\Models\NotificationDelivery;
use App\Models\PushToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

class NotificationSettingsTest extends TestCase
{
    use AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_preferences_show_categories_per_role_with_defaults_and_availability(): void
    {
        $advocate = $this->practiceOwner();
        $data = $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/account/notification-preferences')->assertOk()->json('data.categories');

        // Phase 08 added chamber updates for advocates, Phase 14 messages and community,
        // Phase 16 account updates (verification, support replies, access changes). Network updates are retired.
        $this->assertSame(['hearing_reminders', 'chamber_updates', 'subscription', 'messages', 'community', 'account_updates'], array_column($data, 'key'));
        $channels = collect($data[0]['channels'])->keyBy('channel');
        $this->assertSame(['enabled' => true, 'available' => true, 'locked' => true], collect($channels['in_app'])->except('channel')->all());
        $this->assertSame(['enabled' => true, 'available' => true, 'locked' => false], collect($channels['email'])->except('channel')->all());
        $this->assertSame(['enabled' => true, 'available' => false, 'locked' => false], collect($channels['push'])->except('channel')->all());
        $this->assertSame(['enabled' => false, 'available' => false, 'locked' => false], collect($channels['sms'])->except('channel')->all());

        $client = $this->makeUser(PlatformRole::Client);
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/account/notification-preferences')->assertOk()
            ->assertJsonPath('data.categories.0.key', 'hearing_reminders')
            ->assertJsonPath('data.categories.1.key', 'hearing_updates')
            // Phase 14: clients get chat message alerts; the community is for advocates.
            ->assertJsonPath('data.categories.2.key', 'messages')
            // Phase 16: support replies and account matters from the platform team.
            ->assertJsonPath('data.categories.3.key', 'account_updates')
            ->assertJsonCount(4, 'data.categories');
    }

    public function test_preferences_are_saved_per_user_and_in_app_cannot_be_turned_off(): void
    {
        $client = $this->makeUser(PlatformRole::Client);
        $headers = $this->bearer($client);

        $data = $this->withHeaders($headers)->putJson('/api/v1/account/notification-preferences', [
            'categories' => ['hearing_updates' => ['email' => false, 'sms' => true, 'in_app' => false]],
        ])->assertOk()->json('data.categories');
        $updates = collect(collect($data)->firstWhere('key', 'hearing_updates')['channels'])->keyBy('channel');
        $this->assertFalse($updates['email']['enabled']);
        $this->assertTrue($updates['sms']['enabled']);
        $this->assertTrue($updates['in_app']['enabled']);
        $reminders = collect(collect($data)->firstWhere('key', 'hearing_reminders')['channels'])->keyBy('channel');
        $this->assertTrue($reminders['email']['enabled']);

        $this->withHeaders($headers)->putJson('/api/v1/account/notification-preferences', ['categories' => ['chat' => ['email' => true]]])
            ->assertUnprocessable();
        $this->withHeaders($headers)->putJson('/api/v1/account/notification-preferences', ['categories' => ['hearing_updates' => ['email' => 'often']]])
            ->assertUnprocessable();

        // Advocates have no "hearing updates" category: ignored.
        $advocate = $this->practiceOwner();
        $this->withHeaders($this->bearer($advocate))->putJson('/api/v1/account/notification-preferences', ['categories' => ['hearing_updates' => ['email' => false]]])
            ->assertOk();
        $this->assertSame(0, $advocate->notificationPreferences()->count());
    }

    public function test_delivery_history_lists_only_the_users_own_deliveries(): void
    {
        $user = $this->makeUser(PlatformRole::Client);
        $other = $this->makeUser(PlatformRole::Client);
        foreach ([$user, $user, $other] as $i => $recipient) {
            NotificationDelivery::query()->create([
                'user_id' => $recipient->id, 'category' => 'hearing_updates', 'kind' => 'hearings.cancelled',
                'params' => ['case' => "Case {$i}", 'date' => '20/12/2026'], 'channel' => 'in_app', 'provider' => 'database',
                'status' => 'sent', 'dedupe_key' => "test:{$i}",
            ]);
        }

        $this->withHeaders(['Accept-Language' => 'hi', ...$this->bearer($user)])->getJson('/api/v1/account/notification-deliveries')->assertOk()
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.items.0.title', 'सुनवाई रद्द: Case 1')
            ->assertJsonMissingPath('data.items.0.params')
            ->assertJsonMissingPath('data.items.0.dedupe_key');
    }

    /** Categories of removed features (the advocate network, client fees) stay in the enum so stored rows still load. */
    #[DataProvider('retiredCategories')]
    public function test_stored_categories_of_removed_features_still_load(string $category, string $kind): void
    {
        $advocate = $this->practiceOwner();
        $advocate->notificationPreferences()->create(['category' => $category, 'channel' => 'email', 'enabled' => false]);
        NotificationDelivery::query()->create([
            'user_id' => $advocate->id, 'category' => $category, 'kind' => $kind,
            'params' => ['name' => 'Asha'], 'channel' => 'in_app', 'provider' => 'database', 'status' => 'sent', 'dedupe_key' => "test:{$category}",
        ]);
        $headers = $this->bearer($advocate);

        $keys = array_column($this->withHeaders($headers)->getJson('/api/v1/account/notification-preferences')->assertOk()->json('data.categories'), 'key');
        $this->assertNotContains($category, $keys);
        // The old delivery is listed with the generic title (its translation is gone).
        $this->withHeaders($headers)->getJson('/api/v1/account/notification-deliveries')->assertOk()
            ->assertJsonPath('data.items.0.category', $category)
            ->assertJsonPath('data.items.0.title', __('notifications.fallback.title'));
    }

    /** @return array<string, array{string, string}> */
    public static function retiredCategories(): array
    {
        return [
            'advocate network' => ['network_updates', 'network.connection_request'],
            'client fees' => ['fee_updates', 'fees.reminder'],
        ];
    }

    public function test_push_tokens_are_registered_moved_and_removed_without_being_returned(): void
    {
        $first = $this->makeUser(PlatformRole::Client);
        $second = $this->makeUser(PlatformRole::Client);
        $token = 'ExponentPushToken[xxxxxxxxxxxxxxxxxxxxxx]';

        $this->withHeaders($this->bearer($first))->postJson('/api/v1/account/push-tokens', ['token' => $token, 'platform' => 'android', 'device_name' => 'Pixel'])
            ->assertCreated()->assertJsonPath('data.registered', true)->assertDontSee('xxxxxxxx');
        $this->withHeaders($this->bearer($second))->postJson('/api/v1/account/push-tokens', ['token' => $token, 'platform' => 'android'])->assertCreated();
        $this->assertSame($second->id, PushToken::query()->sole()->user_id); // the device signed in to another account

        $this->withHeaders($this->bearer($first))->deleteJson('/api/v1/account/push-tokens', ['token' => $token])->assertOk();
        $this->assertSame(1, PushToken::query()->count()); // not theirs any more
        $this->withHeaders($this->bearer($second))->deleteJson('/api/v1/account/push-tokens', ['token' => $token])->assertOk();
        $this->assertSame(0, PushToken::query()->count());

        $this->withHeaders($this->bearer($first))->postJson('/api/v1/account/push-tokens', ['token' => 'bad token <script>', 'platform' => 'windows'])
            ->assertUnprocessable()->assertJsonValidationErrors(['token', 'platform']);
    }
}
