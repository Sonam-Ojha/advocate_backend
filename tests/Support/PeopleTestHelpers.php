<?php

namespace Tests\Support;

use App\Enums\PlatformRole;
use App\Models\AdminAuditLog;
use App\Models\AdvocateProfile;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Services\Practice\AdvocateStatistics;
use Illuminate\Testing\TestResponse;

/**
 * Phase 16 group A fixtures (use with AdminTestHelpers, AuthTestHelpers, PracticeTestHelpers): advocates with a profile and a
 * known password, a practice with a client and a case whose names must never reach an admin payload, and assertions for
 * audit entries and notifications.
 */
trait PeopleTestHelpers
{
    protected const CLIENT_RECORD_NAME = 'Confidential Client Rameshwar';

    protected const CASE_TITLE = 'Confidential Case Title Alpha';

    /** @var array<int, string> user id => password */
    protected array $passwords = [];

    /** An advocate with a practice, a profile, one client and one case (counts refreshed). */
    protected function advocateWithPractice(array $attributes = [], array $profile = []): User
    {
        $password = $this->strongPassword();
        $advocate = $this->practiceOwner(['password' => $password, ...$attributes]);
        $this->passwords[$advocate->id] = $password;
        $row = new AdvocateProfile(['enrollment_number' => $profile['enrollment_number'] ?? 'D/'.random_int(1000, 9999).'/2020', 'bar_council' => 'Bar Council of Delhi']);
        $row->user_id = $advocate->id;
        $row->verification_status = $profile['verification_status'] ?? 'unverified';
        $row->save();
        $client = $this->clientOf($advocate, ['name' => self::CLIENT_RECORD_NAME]);
        $this->caseOf($advocate, [$client], ['title' => self::CASE_TITLE]);
        app(AdvocateStatistics::class)->refresh($advocate->id);

        return $advocate->fresh();
    }

    protected function clientAccount(array $attributes = []): User
    {
        $password = $this->strongPassword();
        $user = $this->makeUser(PlatformRole::Client, ['password' => $password, ...$attributes]);
        $this->passwords[$user->id] = $password;

        return $user;
    }

    protected function auditCount(string $action, ?string $targetUuid = null): int
    {
        return AdminAuditLog::query()->where('action', $action)
            ->when($targetUuid !== null, fn ($q) => $q->where('target_uuid', $targetUuid))->count();
    }

    protected function notified(User $user, string $kind): bool
    {
        return NotificationDelivery::query()->where('user_id', $user->id)->where('channel', 'in_app')->where('kind', $kind)->exists();
    }

    /** Signs in with the account's password through the normal (token) sign-in. */
    protected function passwordLogin(User $user): TestResponse
    {
        $this->app['auth']->forgetGuards();
        unset($this->defaultHeaders['Origin'], $this->defaultHeaders['Referer'], $this->defaultHeaders['Authorization'], $this->defaultHeaders['X-CSRF-TOKEN']);

        return $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => $this->passwords[$user->id], 'device_name' => 'test']);
    }
}
