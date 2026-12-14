<?php

namespace Tests\Feature\Phase18;

use App\Enums\NotificationChannel;
use App\Models\AdminAuditLog;
use App\Models\IntegrationSetting;
use App\Models\User;
use App\Services\Billing\Gateways\PaymentGateways;
use App\Services\Notifications\ChannelDrivers;
use App\Services\Platform\Integrations\Integrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 18 stage 4 (docs/PHASE_18_PLAN.md D10): integration settings with write-only, encrypted credentials. */
class IntegrationTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    private const SECRET = 'rzp_secret_value_9f8e7d6c5b4a';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Http::preventStrayRequests();
    }

    private function editor(): User
    {
        return $this->adminWith(['integrations.view', 'integrations.edit']);
    }

    public function test_credentials_are_encrypted_write_only_and_take_the_place_of_env_values(): void
    {
        config(['legalworkspace.subscriptions.gateways.razorpay.key_id' => 'env_key_id']);
        app()->forgetInstance(Integrations::class);
        $admin = $this->editor();

        $this->asAdmin($admin, reauth: false)->putJson('/api/v1/admin/integrations/payment/razorpay', ['credentials' => ['key_secret' => self::SECRET], 'reason' => 'Keys'])
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $response = $this->asAdmin($admin)->putJson('/api/v1/admin/integrations/payment/razorpay', [
            'credentials' => ['key_id' => 'rzp_live_key_id_1234', 'key_secret' => self::SECRET, 'webhook_secret' => 'whsec_abcdefghijkl'],
            'reason' => 'Owner approved Razorpay keys',
        ])->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
        $razorpay = collect(collect($response->json('data.items'))->firstWhere('category', 'payment')['providers'])->firstWhere('key', 'razorpay');
        $secret = collect($razorpay['credentials'])->firstWhere('key', 'key_secret');
        $this->assertSame(['key' => 'key_secret', 'set' => true, 'hint' => '••••5b4a', 'source' => 'console'], $secret);

        // Stored encrypted; never in the audit log; drivers read it in place of .env.
        $raw = (string) DB::table('integration_settings')->where('category', 'payment')->value('credentials');
        $this->assertStringNotContainsString(self::SECRET, $raw);
        $this->assertStringNotContainsString(self::SECRET, (string) json_encode(AdminAuditLog::query()->get()->toArray()));
        $audit = AdminAuditLog::query()->where('action', 'integrations.provider.updated')->sole();
        $this->assertSame(['razorpay.key_id', 'razorpay.key_secret', 'razorpay.webhook_secret'], $audit->changes['after']['credentials_set']);
        $this->assertSame('rzp_live_key_id_1234', config('legalworkspace.subscriptions.gateways.razorpay.key_id'));
        $this->assertSame(self::SECRET, config('legalworkspace.subscriptions.gateways.razorpay.key_secret'));
        $this->assertTrue(app(PaymentGateways::class)->driver('razorpay')->configured());

        // A fresh application (another request or worker) gets the same values from the store.
        app()->forgetInstance(Integrations::class);
        config(['legalworkspace.subscriptions.gateways.razorpay.key_secret' => null]);
        app(Integrations::class)->apply();
        $this->assertSame(self::SECRET, config('legalworkspace.subscriptions.gateways.razorpay.key_secret'));

        // Removing a saved value brings back the .env value.
        $this->asAdmin($admin)->putJson('/api/v1/admin/integrations/payment/razorpay', ['credentials' => ['key_id' => null], 'reason' => 'Back to env'])->assertOk();
        $this->assertSame('env_key_id', config('legalworkspace.subscriptions.gateways.razorpay.key_id'));
    }

    public function test_switches_providers_and_honest_missing_drivers(): void
    {
        $admin = $this->editor();
        $this->asAdmin($admin)->putJson('/api/v1/admin/integrations/push', ['enabled' => true, 'provider' => 'expo', 'reason' => 'Turn on push'])->assertOk();
        $this->assertTrue(app(ChannelDrivers::class)->enabled(NotificationChannel::Push));
        $this->assertSame('expo', app(ChannelDrivers::class)->providerName(NotificationChannel::Push));
        $push = fn () => collect($this->asAdmin($admin)->getJson('/api/v1/admin/integrations')->json('data.items'))->firstWhere('category', 'push');
        $this->assertFalse($push()['development_only']);
        // The log adapter sends nothing: the console says "development only", never "delivering".
        $this->asAdmin($admin)->putJson('/api/v1/admin/integrations/push', ['provider' => 'log', 'reason' => 'Back to the log adapter'])->assertOk();
        $this->assertTrue($push()['development_only']);
        $this->asAdmin($admin)->putJson('/api/v1/admin/integrations/push', ['provider' => 'expo', 'reason' => 'Turn on push'])->assertOk();

        // A provider without a driver can hold credentials but cannot be selected.
        $this->asAdmin($admin)->putJson('/api/v1/admin/integrations/sms/msg91', ['credentials' => ['auth_key' => 'msg91-auth-key-000111'], 'settings' => ['sender_id' => 'LWSPCE'], 'reason' => 'Prepare'])->assertOk();
        $this->asAdmin($admin)->putJson('/api/v1/admin/integrations/sms', ['provider' => 'msg91', 'reason' => 'Switch'])->assertUnprocessable()
            ->assertJsonPath('code', 'driver_missing');
        $this->asAdmin($admin)->putJson('/api/v1/admin/integrations/payment', ['enabled' => true, 'reason' => 'x x x'])->assertUnprocessable();
        $this->asAdmin($admin)->putJson('/api/v1/admin/integrations/sms/msg91', ['credentials' => ['password' => 'x'], 'reason' => 'Bad'])->assertUnprocessable();
        $this->asAdmin($admin)->putJson('/api/v1/admin/integrations/email/smtp', ['settings' => ['host' => 'smtp.example.test', 'port' => 587, 'from_address' => 'no-reply@example.test'], 'reason' => 'SMTP'])->assertOk();
        $this->assertSame('smtp.example.test', config('mail.mailers.smtp.host'));
        $this->assertSame('no-reply@example.test', config('mail.from.address'));

        // The check never calls a provider (stray HTTP requests would fail this test).
        $this->asAdmin($admin)->postJson('/api/v1/admin/integrations/push/check')->assertOk()->assertJsonPath('data.result', 'ok');
        $this->asAdmin($admin)->postJson('/api/v1/admin/integrations/sms/check')->assertOk()->assertJsonPath('data.result', 'disabled');
        $this->asAdmin($admin)->putJson('/api/v1/admin/integrations/payment', ['provider' => 'razorpay', 'reason' => 'Select'])->assertOk();
        $this->asAdmin($admin)->postJson('/api/v1/admin/integrations/payment/check')->assertOk()->assertJsonPath('data.result', 'credentials_missing');
        $this->assertSame('credentials_missing', IntegrationSetting::query()->where('category', 'payment')->value('last_check_result'));
    }

    public function test_permissions(): void
    {
        $viewer = $this->adminWith(['integrations.view']);
        $this->asAdmin($viewer)->getJson('/api/v1/admin/integrations')->assertOk()->assertJsonCount(5, 'data.items');
        $this->asAdmin($viewer)->putJson('/api/v1/admin/integrations/push', ['enabled' => true, 'reason' => 'Try it'])->assertForbidden();
        $this->asAdmin($viewer)->getJson('/api/v1/admin/integrations/nothing')->assertStatus(405);
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($this->practiceOwner()))->getJson('/api/v1/admin/integrations')->assertForbidden();
    }
}
