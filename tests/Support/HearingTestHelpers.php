<?php

namespace Tests\Support;

use App\Enums\PlatformRole;
use App\Models\Client;
use App\Models\LegalCase;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Phase 07 fixtures (use with AuthTestHelpers + PracticeTestHelpers).
 * "Now" is fixed at 8 Dec 2026, 10:00 in Asia/Kolkata (04:30 UTC).
 */
trait HearingTestHelpers
{
    protected function freezeNow(string $local = '2026-12-08 10:00'): void
    {
        Carbon::setTestNow(Carbon::parse($local, 'Asia/Kolkata')->utc());
    }

    /** A client record of $advocate linked to a new client portal account. */
    protected function portalClient(User $advocate, array $userAttributes = []): array
    {
        $user = $this->makeUser(PlatformRole::Client, $userAttributes);
        $client = $this->clientOf($advocate);
        $client->forceFill(['user_id' => $user->id])->save();

        return [$client, $user];
    }

    /** @param array<int, Client> $clients */
    protected function scheduleOn(User $advocate, LegalCase $case, array $data): string
    {
        return $this->withHeaders($this->bearer($advocate))
            ->postJson("/api/v1/cases/{$case->uuid}/hearings", $data)
            ->assertCreated()
            ->json('data.hearing.uuid');
    }
}
