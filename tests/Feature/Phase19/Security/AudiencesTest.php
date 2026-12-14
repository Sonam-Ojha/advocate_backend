<?php

namespace Tests\Feature\Phase19\Security;

use App\Enums\PlatformRole;
use App\Models\NotificationDelivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 19 (D11, R10): campaigns and announcements reach advocates only, clients only, or both — never Super Admin accounts or
 * accounts with another role, and never suspended accounts.
 */
class AudiencesTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    /** @var array<string, User> */
    private array $people;

    private User $sender;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->sender = $this->ownerAdmin();
        $advocateAdmin = $this->practiceOwner();
        $this->adminWith(['dashboard.view'], $advocateAdmin);
        $this->people = [
            'advocate' => $this->practiceOwner(),
            'client' => $this->makeUser(PlatformRole::Client),
            'advocate_admin' => $advocateAdmin, // an advocate who also has console access is still an advocate
            'super_admin' => $this->adminWith('super_admin'),
            'suspended_advocate' => $this->practiceOwner(['status' => 'suspended']),
            'suspended_client' => $this->makeUser(PlatformRole::Client, ['status' => 'suspended']),
        ];
    }

    /** @return list<string> who got $kind in-app */
    private function reached(string $kind): array
    {
        $ids = NotificationDelivery::query()->where('kind', $kind)->where('channel', 'in_app')->pluck('user_id')->all();

        return array_values(array_keys(array_filter($this->people, fn (User $u) => in_array($u->id, $ids, true))));
    }

    /** @return array<string, list<string>> */
    public static function audiences(): array
    {
        return [
            'advocates and clients' => ['all', ['advocate', 'client'], ['advocate', 'client', 'advocate_admin']],
            'advocates only' => ['advocates', ['advocate'], ['advocate', 'advocate_admin']],
            'clients only' => ['clients', ['client'], ['client']],
        ];
    }

    /**
     * @param  list<string>  $roles
     * @param  list<string>  $expected
     */
    #[DataProvider('audiences')]
    public function test_a_campaign_reaches_exactly_its_audience(string $audience, array $roles, array $expected): void
    {
        $uuid = $this->asAdmin($this->sender)->postJson('/api/v1/admin/campaigns', [
            'title_en' => 'Notice', 'title_hi' => 'सूचना', 'body_en' => 'Body', 'body_hi' => 'विवरण',
            'audience' => $audience, 'channels' => ['in_app'],
        ])->assertCreated()->json('data.uuid');
        $this->asAdmin($this->sender)->postJson("/api/v1/admin/campaigns/{$uuid}/send", ['reason' => 'Audience check'])->assertOk();

        $this->assertEqualsCanonicalizing($expected, $this->reached('platform_campaign'));
    }

    /**
     * @param  list<string>  $roles
     * @param  list<string>  $expected
     */
    #[DataProvider('audiences')]
    public function test_an_announcement_reaches_exactly_its_audience(string $audience, array $roles, array $expected): void
    {
        $uuid = $this->asAdmin($this->sender)->postJson('/api/v1/admin/announcements', [
            'type' => 'feature', 'priority' => 'normal', 'title_en' => 'Notice', 'body_en' => 'Body',
            'audience_roles' => $roles, 'notify' => true,
        ])->assertCreated()->json('data.uuid');
        $this->asAdmin($this->sender)->postJson("/api/v1/admin/announcements/{$uuid}/publish")->assertOk();

        $this->assertEqualsCanonicalizing($expected, $this->reached('announcements.published'));
    }

    public function test_a_selected_campaign_never_reaches_an_admin_account(): void
    {
        $uuid = $this->asAdmin($this->sender)->postJson('/api/v1/admin/campaigns', [
            'title_en' => 'Notice', 'title_hi' => 'सूचना', 'body_en' => 'Body', 'body_hi' => 'विवरण',
            'audience' => 'selected', 'channels' => ['in_app'],
            'users' => [$this->people['client']->uuid, $this->people['super_admin']->uuid],
        ])->assertCreated()->json('data.uuid');
        $this->asAdmin($this->sender)->postJson("/api/v1/admin/campaigns/{$uuid}/send", ['reason' => 'Audience check'])->assertOk();

        $this->assertSame(['client'], $this->reached('platform_campaign'));
        $this->assertFalse(NotificationDelivery::query()->where('user_id', $this->sender->id)->exists());
    }
}
