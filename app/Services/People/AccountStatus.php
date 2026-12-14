<?php

namespace App\Services\People;

use App\Enums\PlatformRole;
use App\Enums\RestrictionKind;
use App\Enums\UserStatus;
use App\Models\AccountAdminNote;
use App\Models\User;
use App\Models\UserRestriction;
use App\Services\Admin\AdminAccess;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\AdminNotices;
use App\Services\Auth\UserSessions;
use App\Services\Moderation\Moderation;
use App\Services\Moderation\Restrictions;
use App\Support\Api\ApiAbort;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Account-level actions of the Super Admin on advocates and clients (Phase 16, group A): suspend, restore, sign out everywhere,
 * moderation restrictions and internal notes. Every action is audited (AdminAudit) with the reason; nothing deletes data.
 * Accounts that hold admin access are refused here (`target_is_admin`): they are managed in the admins module.
 */
class AccountStatus
{
    public function __construct(
        private readonly AdminAccess $access,
        private readonly AdminAudit $audit,
        private readonly AdminNotices $notices,
        private readonly Moderation $moderation,
        private readonly Restrictions $restrictions,
    ) {}

    /** The advocate or client with this uuid (404 for anyone else, including admin-only accounts). */
    public function find(string $uuid, PlatformRole $role): User
    {
        $user = User::query()->role($role->value)->where('uuid', $uuid)->first();

        return $user ?? ApiAbort::with(__('admin_people.errors.not_found'), 'not_found', 404);
    }

    public function isAdmin(User $user): bool
    {
        return $user->hasRole(PlatformRole::SuperAdmin->value) || $this->access->for($user) !== null;
    }

    public function ensureManageable(User $target, User $actor): void
    {
        if ($target->id === $actor->id || $this->isAdmin($target)) {
            ApiAbort::with(__('admin_people.errors.target_is_admin'), 'target_is_admin', 403);
        }
    }

    public function suspend(User $target, string $reason, User $actor, string $module): void
    {
        $this->ensureManageable($target, $actor);
        if ($target->status !== UserStatus::Active) {
            ApiAbort::with(__('admin_people.errors.not_active'), 'account_not_active', 409);
        }
        $before = $target->status->value;
        DB::transaction(function () use ($target) {
            $target->forceFill(['status' => UserStatus::Suspended])->save();
            $this->endSessions($target, UserSessions::ACCOUNT_INACTIVE);
        });
        $this->audit->record("{$module}.suspend", $module, $this->target($target, $module), ['status' => $before], ['status' => 'suspended'], $reason, actor: $actor);
        $this->notify($target, 'suspended');
    }

    public function restore(User $target, string $reason, User $actor, string $module): void
    {
        $this->ensureManageable($target, $actor);
        if ($target->status === UserStatus::Active) {
            ApiAbort::with(__('admin_people.errors.already_active'), 'already_active', 409);
        }
        // A moderation suspension is lifted in the moderation console, where its history lives.
        if ($this->restrictions->active($target, RestrictionKind::Suspension) !== null) {
            ApiAbort::with(__('admin_people.errors.moderation_suspension'), 'moderation_suspension_active', 409);
        }
        $before = $target->status->value;
        $target->forceFill(['status' => UserStatus::Active])->save();
        $this->audit->record("{$module}.restore", $module, $this->target($target, $module), ['status' => $before], ['status' => 'active'], $reason, actor: $actor);
        $this->notify($target, 'restored');
    }

    public function revokeSessions(User $target, string $reason, User $actor, string $module): void
    {
        $this->ensureManageable($target, $actor);
        $tokens = $this->endSessions($target);
        $this->audit->record("{$module}.revoke_sessions", $module, $this->target($target, $module), null, ['tokens_revoked' => $tokens], $reason, actor: $actor);
        $this->notify($target, 'sessions_revoked');
    }

    /** A Phase 14 restriction (community or messaging) with an end date, through the moderation service. */
    public function restrict(User $target, RestrictionKind $kind, int $days, string $reason, User $actor, string $module): UserRestriction
    {
        $this->ensureManageable($target, $actor);
        $restriction = $this->moderation->restrict($actor, $target, $kind, $days, $reason);
        $this->audit->record("{$module}.restrict", $module, $this->target($target, $module), null,
            ['kind' => $kind->value, 'days' => $days, 'ends_at' => $restriction->ends_at?->toIso8601String()], $reason, actor: $actor);

        return $restriction;
    }

    public function addNote(User $target, string $body, User $actor, string $module): AccountAdminNote
    {
        $note = AccountAdminNote::query()->create(['user_id' => $target->id, 'author_id' => $actor->id, 'body' => $body]);
        // The note text stays out of the audit log (it is internal and may be long); the entry points to it.
        $this->audit->record("{$module}.note_added", $module, $this->target($target, $module), null, ['note' => $note->uuid], actor: $actor);

        return $note->setRelation('author', $actor);
    }

    /**
     * Ends every app token and every browser session (Phase 19: the `user_sessions` rows, refused on their next request with any
     * session driver; with the database driver the rows of `sessions` are removed as well); the remember-me cookie stops working.
     */
    public function endSessions(User $user, string $reason = UserSessions::ADMIN_REVOKED): int
    {
        $tokens = $user->tokens()->delete();
        // Phase 19 (D3): website sessions end with any session driver (refused on their next request).
        app(UserSessions::class)->endAll($user, $reason);
        $table = (string) config('session.table', 'sessions');
        if (config('session.driver') === 'database' && Schema::hasTable($table)) {
            DB::table($table)->where('user_id', $user->id)->delete();
        }
        $user->forceFill(['remember_token' => Str::random(60)])->save();

        return (int) $tokens;
    }

    /** @return array{type: string, uuid: string} */
    public function target(User $user, string $module): array
    {
        return ['type' => $module === 'clients' ? 'client' : 'advocate', 'uuid' => (string) $user->uuid];
    }

    private function notify(User $user, string $event): void
    {
        $this->notices->send($user, "account_status.{$event}", [], "account_status:{$user->id}:{$event}:".now()->getTimestamp());
    }
}
