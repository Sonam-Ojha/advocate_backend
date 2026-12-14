<?php

namespace App\Services\People;

use App\Enums\DeletionRequestStatus;
use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\AccountDeletionRequest;
use App\Models\User;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\AdminNotices;
use App\Support\Api\ApiAbort;
use Illuminate\Support\Facades\DB;

/**
 * Account deletion requests (Phase 16). Advocates and clients ask; an admin with `advocates.edit` / `clients.edit` approves
 * (the account is deactivated and signed out everywhere) or declines with a response the account holder sees.
 * **No data is erased**: erasure of practice data needs a data-retention policy from the owner first. Accounts that hold admin
 * access are never handled here.
 */
class AccountDeletions
{
    public function __construct(
        private readonly AccountStatus $accounts,
        private readonly AdminAudit $audit,
        private readonly AdminNotices $notices,
    ) {}

    /** The role a deletion request is filed under: advocate or client (null for anyone else). */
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

    public function request(User $user, ?string $reason): AccountDeletionRequest
    {
        $role = $this->roleOf($user);
        if ($role === null || $this->accounts->isAdmin($user)) {
            ApiAbort::with(__('admin_people.errors.deletion_admin'), 'deletion_not_available', 403);
        }

        return DB::transaction(function () use ($user, $reason, $role) {
            $pending = AccountDeletionRequest::query()->where('user_id', $user->id)
                ->where('status', DeletionRequestStatus::Pending->value)->lockForUpdate()->exists();
            if ($pending) {
                ApiAbort::with(__('admin_people.errors.deletion_pending'), 'deletion_pending', 409);
            }

            return AccountDeletionRequest::query()->create([
                'user_id' => $user->id,
                'role' => $role->value,
                'reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
                'status' => DeletionRequestStatus::Pending,
            ]);
        });
    }

    public function cancel(AccountDeletionRequest $request): AccountDeletionRequest
    {
        $this->ensurePending($request);
        $request->forceFill(['status' => DeletionRequestStatus::Cancelled, 'cancelled_at' => now()])->save();

        return $request;
    }

    public function approve(AccountDeletionRequest $request, User $actor, ?string $response, string $module): AccountDeletionRequest
    {
        $this->ensurePending($request);
        $user = $request->user;
        $this->accounts->ensureManageable($user, $actor);
        $before = ['status' => $user->status->value];

        DB::transaction(function () use ($request, $actor, $response, $user) {
            $request->forceFill([
                'status' => DeletionRequestStatus::Approved, 'response' => $response,
                'decided_by' => $actor->id, 'decided_at' => now(),
            ])->save();
            $user->forceFill(['status' => UserStatus::Deactivated])->save();
            $this->accounts->endSessions($user);
        });
        $this->audit->record("{$module}.deletion_approved", $module, ['type' => 'deletion_request', 'uuid' => (string) $request->uuid],
            $before + ['account' => $user->uuid], ['status' => 'deactivated', 'account' => $user->uuid, 'data_erased' => false], $response, actor: $actor);
        $this->notices->send($user, 'deletion.approved', [], "deletion:{$request->id}:approved", ['type' => 'deletion_request', 'request' => (string) $request->uuid]);

        return $request;
    }

    public function decline(AccountDeletionRequest $request, User $actor, string $response, string $module): AccountDeletionRequest
    {
        $this->ensurePending($request);
        $this->accounts->ensureManageable($request->user, $actor);
        $request->forceFill([
            'status' => DeletionRequestStatus::Declined, 'response' => $response,
            'decided_by' => $actor->id, 'decided_at' => now(),
        ])->save();
        $this->audit->record("{$module}.deletion_declined", $module, ['type' => 'deletion_request', 'uuid' => (string) $request->uuid],
            ['status' => 'pending'], ['status' => 'declined', 'account' => $request->user->uuid], $response, actor: $actor);
        $this->notices->send($request->user, 'deletion.declined', [], "deletion:{$request->id}:declined", ['type' => 'deletion_request', 'request' => (string) $request->uuid]);

        return $request;
    }

    private function ensurePending(AccountDeletionRequest $request): void
    {
        if ($request->status !== DeletionRequestStatus::Pending) {
            ApiAbort::with(__('admin_people.errors.deletion_closed'), 'deletion_closed', 409);
        }
    }
}
