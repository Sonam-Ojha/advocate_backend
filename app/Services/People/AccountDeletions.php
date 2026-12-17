<?php

namespace App\Services\People;

use App\Enums\DeletionRequestStatus;
use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\AccountDeletionRequest;
use App\Models\User;
use App\Services\Auth\UserSessions;
use App\Support\Api\ApiAbort;
use Illuminate\Support\Facades\DB;

/**
 * Account deletion (advocates and clients, from the app or the website). Asking closes the account at once: it is
 * deactivated and signed out everywhere, and the admin lists show it as deleted. **No data is erased**: erasure of
 * practice data needs a data-retention policy from the owner first. Accounts that hold admin access cannot use this.
 */
class AccountDeletions
{
    public function __construct(private readonly AccountStatus $accounts) {}

    /** The role a deletion is filed under: advocate or client (null for anyone else). */
    public function roleOf(User $user): ?PlatformRole
    {
        return match (true) {
            $user->hasRole(PlatformRole::Advocate->value) => PlatformRole::Advocate,
            $user->hasRole(PlatformRole::Client->value) => PlatformRole::Client,
            default => null,
        };
    }

    public function latest(User $user): ?AccountDeletionRequest
    {
        return AccountDeletionRequest::query()->where('user_id', $user->id)->latest('id')->first();
    }

    /** Closes the account now (deactivated, every session ended) and keeps the request as the record of it. */
    public function request(User $user, ?string $reason): AccountDeletionRequest
    {
        $role = $this->roleOf($user);
        if ($role === null || $this->accounts->isAdmin($user)) {
            ApiAbort::with(__('admin_people.errors.deletion_admin'), 'deletion_not_available', 403);
        }

        return DB::transaction(function () use ($user, $reason, $role) {
            $row = AccountDeletionRequest::query()->create([
                'user_id' => $user->id,
                'role' => $role->value,
                'reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
                'status' => DeletionRequestStatus::Approved,
            ]);
            $row->forceFill(['decided_at' => now()])->save();
            $user->forceFill(['status' => UserStatus::Deactivated])->save();
            $this->accounts->endSessions($user, UserSessions::ACCOUNT_INACTIVE);

            return $row;
        });
    }
}
