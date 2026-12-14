<?php

namespace Tests\Feature\Auth;

use App\Enums\OtpPurpose;
use App\Models\OtpCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OtpPruneTest extends TestCase
{
    use RefreshDatabase;

    private function code(string $phone, \DateTimeInterface $expiresAt, ?string $outcome = null): OtpCode
    {
        return OtpCode::create([
            'phone' => $phone,
            'purpose' => OtpPurpose::Login,
            'code_hash' => str_repeat('a', 64),
            'expires_at' => $expiresAt,
            'outcome' => $outcome,
        ]);
    }

    public function test_prune_deletes_only_closed_codes_expired_for_more_than_a_day(): void
    {
        $old = $this->code('+919000000101', now()->subDays(2), 'expired');
        $recent = $this->code('+919000000102', now()->subHours(2), 'expired');
        $live = $this->code('+919000000103', now()->addMinutes(5));
        // Not yet counted by legalworkspace:record-otp-expiries: kept for now.
        $uncounted = $this->code('+919000000104', now()->subDays(2));
        // Backstop: after a week a code goes even if it was never counted.
        $stale = $this->code('+919000000105', now()->subDays(8));

        $this->artisan('model:prune', ['--model' => [OtpCode::class]])->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
        $this->assertModelExists($live);
        $this->assertModelExists($uncounted);
        $this->assertModelMissing($stale);
    }

    public function test_prune_is_scheduled_daily(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('model:prune')
            ->assertSuccessful();
    }
}
