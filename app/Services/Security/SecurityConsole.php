<?php

namespace App\Services\Security;

use App\Enums\AdminStatus;
use App\Enums\PlatformRole;
use App\Enums\SecurityAlertStatus;
use App\Models\PlatformAdmin;
use App\Models\SecurityAlert;
use App\Models\User;
use App\Models\UserSession;
use App\Services\Admin\AdminAccess;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\AdminSearch;
use App\Services\Auth\UserSessions;
use App\Support\Api\ApiAbort;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The console side of the security center (Phase 19, D3, D4, D13): security alerts (list, acknowledge, resolve with a note),
 * the admin sessions overview and the sessions of one advocate or client. Account-level data only: names, masked contacts,
 * device labels and masked networks — never a full IP address, a session key or a token. Every change is audited.
 */
class SecurityConsole
{
    public function __construct(
        private readonly AdminAccess $access,
        private readonly AdminAudit $audit,
        private readonly UserSessions $sessions,
    ) {}

    // ── Alerts ───────────────────────────────────────────────────────────

    /** @param  array{status?: ?string, severity?: ?string, rule?: ?string}  $filters */
    public function alerts(array $filters): Builder
    {
        return SecurityAlert::query()->with(['user', 'acknowledgedBy', 'resolvedBy'])
            ->when($filters['status'] ?? null, fn (Builder $q, string $v) => $q->where('status', $v))
            ->when($filters['severity'] ?? null, fn (Builder $q, string $v) => $q->where('severity', $v))
            ->when($filters['rule'] ?? null, fn (Builder $q, string $v) => $q->where('rule', $v))
            ->latest('last_seen_at')->latest('id');
    }

    /** @return array{open: int, open_high: int, acknowledged: int} */
    public function alertCounts(): array
    {
        return [
            'open' => SecurityAlert::query()->where('status', SecurityAlertStatus::Open)->count(),
            'open_high' => SecurityAlert::query()->where('status', SecurityAlertStatus::Open)->where('severity', 'high')->count(),
            'acknowledged' => SecurityAlert::query()->where('status', SecurityAlertStatus::Acknowledged)->count(),
        ];
    }

    public function findAlert(string $uuid): SecurityAlert
    {
        return SecurityAlert::query()->with(['user', 'acknowledgedBy', 'resolvedBy'])->where('uuid', $uuid)->first()
            ?? ApiAbort::with(__('security.errors.alert_not_found'), 'not_found', 404);
    }

    public function acknowledge(SecurityAlert $alert, User $actor, ?string $note): SecurityAlert
    {
        if ($alert->status !== SecurityAlertStatus::Open) {
            ApiAbort::with(__('security.errors.alert_not_open'), 'alert_not_open', 409);
        }
        $alert->forceFill(['status' => SecurityAlertStatus::Acknowledged, 'acknowledged_by' => $actor->id, 'acknowledged_at' => now()])->save();
        $this->audit->record('security.alert_acknowledged', 'security', ['type' => 'security_alert', 'uuid' => (string) $alert->uuid],
            ['status' => 'open'], ['status' => 'acknowledged'], $note, actor: $actor);

        return $alert->refresh()->load(['user', 'acknowledgedBy', 'resolvedBy']);
    }

    public function resolve(SecurityAlert $alert, User $actor, string $note): SecurityAlert
    {
        if ($alert->status === SecurityAlertStatus::Resolved) {
            ApiAbort::with(__('security.errors.alert_resolved'), 'alert_resolved', 409);
        }
        $before = $alert->status->value;
        $alert->forceFill([
            'status' => SecurityAlertStatus::Resolved, 'resolved_by' => $actor->id, 'resolved_at' => now(), 'resolution_note' => $note,
            'acknowledged_by' => $alert->acknowledged_by ?? $actor->id, 'acknowledged_at' => $alert->acknowledged_at ?? now(),
        ])->save();
        $this->audit->record('security.alert_resolved', 'security', ['type' => 'security_alert', 'uuid' => (string) $alert->uuid],
            ['status' => $before], ['status' => 'resolved'], $note, actor: $actor);

        return $alert->refresh()->load(['user', 'acknowledgedBy', 'resolvedBy']);
    }

    /** @return array<string, mixed> */
    public function alertPayload(SecurityAlert $alert): array
    {
        return [
            'uuid' => (string) $alert->uuid,
            'rule' => $alert->rule->value,
            'severity' => $alert->severity->value,
            'status' => $alert->status->value,
            'user' => $this->person($alert->user),
            'network' => $alert->network,
            'device' => $alert->device_label,
            'channel' => $alert->channel,
            'occurrences' => (int) $alert->occurrences,
            'details' => (array) $alert->details,
            'first_seen_at' => $alert->first_seen_at?->toIso8601String(),
            'last_seen_at' => $alert->last_seen_at?->toIso8601String(),
            'acknowledged' => $alert->acknowledged_at === null ? null : ['by' => $alert->acknowledgedBy?->name, 'at' => $alert->acknowledged_at->toIso8601String()],
            'resolved' => $alert->resolved_at === null ? null : ['by' => $alert->resolvedBy?->name, 'at' => $alert->resolved_at->toIso8601String(), 'note' => $alert->resolution_note],
        ];
    }

    // ── Admin sessions overview ──────────────────────────────────────────

    /** @return list<array<string, mixed>> open website sessions in which the console was opened, newest activity first */
    public function adminSessions(User $me): array
    {
        $admins = PlatformAdmin::query()->with('user')->where('status', AdminStatus::Active)->get()->keyBy('user_id');

        return UserSession::query()->with('user')->whereNull('ended_at')->whereNotNull('admin_started_at')
            ->whereIn('user_id', $admins->keys())
            ->latest('last_seen_at')->limit(200)->get()
            ->map(function (UserSession $row) use ($admins, $me) {
                $admin = $admins->get($row->user_id);
                $idleMinutes = (int) config('legalworkspace.admin.session_idle_minutes', 30);

                return [
                    'uuid' => (string) $row->uuid,
                    'admin' => [
                        'uuid' => (string) $admin?->uuid,
                        'name' => $row->user?->name,
                        'email' => AdminSearch::maskEmail($row->user?->email),
                        'is_owner' => (bool) $admin?->isOwner(),
                        'is_me' => $row->user_id === $me->id,
                        'two_factor_enabled' => (bool) $admin?->hasTwoFactor(),
                    ],
                    'device' => $row->device_label,
                    'network' => $row->network,
                    'console_opened_at' => $row->admin_started_at?->toIso8601String(),
                    'last_seen_at' => $row->last_seen_at?->toIso8601String(),
                    'recently_active' => $row->last_seen_at !== null && $row->last_seen_at->gte(now()->subMinutes($idleMinutes)),
                    'created_at' => $row->created_at?->toIso8601String(),
                ];
            })->values()->all();
    }

    /** Ends an admin's website session (re-auth + reason on the route). Never your own, never the Owner Admin's unless you are the owner. */
    public function endAdminSession(string $uuid, User $actor, string $reason): void
    {
        $row = UserSession::query()->with('user')->where('uuid', $uuid)->whereNull('ended_at')->whereNotNull('admin_started_at')->first();
        $target = $row?->user === null ? null : $this->access->rowOf($row->user);
        if ($row === null || $target === null) {
            ApiAbort::with(__('security.errors.session_not_found'), 'not_found', 404);
        }
        if ($row->user_id === $actor->id) {
            ApiAbort::with(__('security.errors.not_yourself'), 'not_yourself', 403);
        }
        if ($target->isOwner() && ! (bool) $this->access->for($actor)?->isOwner()) {
            ApiAbort::with(__('security.errors.owner_protected'), 'owner_protected', 403);
        }
        $this->sessions->endOther($row, UserSessions::ADMIN_REVOKED);
        $this->audit->record('security.admin_session_ended', 'security', ['type' => 'admin', 'uuid' => (string) $target->uuid],
            null, ['session' => (string) $row->uuid, 'device' => $row->device_label], $reason, actor: $actor);
    }

    // ── Sessions of one advocate or client ───────────────────────────────

    /** The advocate or client with this uuid (404 otherwise; admins are managed in the admin overview: 403 target_is_admin). */
    public function person(?User $user): ?array
    {
        if ($user === null) {
            return null;
        }
        $role = match (true) {
            $user->hasRole(PlatformRole::Advocate->value) => 'advocate',
            $user->hasRole(PlatformRole::Client->value) => 'client',
            $user->hasRole(PlatformRole::SuperAdmin->value) => 'admin',
            default => null,
        };

        return ['uuid' => (string) $user->uuid, 'name' => $user->name, 'email' => AdminSearch::maskEmail($user->email), 'role' => $role,
            'is_admin' => $role === 'admin' || $this->access->for($user) !== null];
    }

    public function findPerson(string $uuid): User
    {
        $user = User::query()->role([PlatformRole::Advocate->value, PlatformRole::Client->value])->where('uuid', $uuid)->first();

        return $user ?? ApiAbort::with(__('security.errors.person_not_found'), 'not_found', 404);
    }

    /** @return list<array<string, mixed>> app sign-ins and website sessions of one person */
    public function personSessions(User $user): array
    {
        $apps = $user->tokens()->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('last_used_at')->latest('id')->limit(50)->get()
            ->map(fn (PersonalAccessToken $t) => [
                'id' => (string) $t->getKey(), 'kind' => 'app', 'device' => $t->name, 'network' => null,
                'last_seen_at' => $t->last_used_at?->toIso8601String(), 'created_at' => $t->created_at?->toIso8601String(),
            ]);
        $web = $this->sessions->open($user)->map(fn (UserSession $s) => [
            'id' => (string) $s->uuid, 'kind' => 'web', 'device' => $s->device_label, 'network' => $s->network,
            'last_seen_at' => $s->last_seen_at?->toIso8601String(), 'created_at' => $s->created_at?->toIso8601String(),
        ]);

        return $apps->concat($web)->values()->all();
    }

    /** Ends one app sign-in (numeric id) or website session (uuid) of an advocate or client. */
    public function endPersonSession(User $user, string $id, User $actor, string $reason): void
    {
        if ($user->id === $actor->id || $this->access->for($user) !== null) {
            ApiAbort::with(__('security.errors.target_is_admin'), 'target_is_admin', 403);
        }
        if (ctype_digit($id)) {
            $token = $user->tokens()->whereKey((int) $id)->first();
            if ($token === null) {
                ApiAbort::with(__('security.errors.session_not_found'), 'not_found', 404);
            }
            $device = $token->name;
            DB::transaction(fn () => $token->delete());
            $kind = 'app';
        } else {
            $row = $this->sessions->findOpen($user, $id);
            if ($row === null) {
                ApiAbort::with(__('security.errors.session_not_found'), 'not_found', 404);
            }
            $device = $row->device_label;
            $this->sessions->endOther($row, UserSessions::ADMIN_REVOKED);
            $kind = 'web';
        }
        $module = $user->hasRole(PlatformRole::Client->value) ? 'client' : 'advocate';
        $this->audit->record('security.session_ended', 'security', ['type' => $module, 'uuid' => (string) $user->uuid],
            null, ['kind' => $kind, 'device' => $device], $reason, actor: $actor);
    }
}
