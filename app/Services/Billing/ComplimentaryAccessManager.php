<?php

namespace App\Services\Billing;

use App\Enums\BillingAuditType;
use App\Enums\ComplimentaryType;
use App\Models\ComplimentaryAccess;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Complimentary (free) access granted by the Super Admin (Phase 11):
 * lifetime, or temporary until a date. Grant, change (a later or an
 * earlier expiry date, lifetime ↔ temporary), revoke and reactivate at any
 * time; every step keeps its reason and is written to the audit log, and
 * old rows stay as the access history (a reactivation is a new row, the
 * revoked one keeps its revocation). The advocate is identified only by
 * the account the admin picked — never by a hardcoded id, email or number.
 *
 * Owner decision 2026-12-13: `system` rows (the Owner Admin's own access when they also practise) are made only by the
 * `legalworkspace:owner-entitlement` command, with no acting user (`$actor` null); the console cannot change them.
 *
 * Phase 17 D5: a grant may name a plan (`subscription_plan_id`): the advocate then gets that plan's current
 * entitlements instead of every feature without limits. `$plan` false in change() / reactivate() = keep.
 */
class ComplimentaryAccessManager
{
    public function __construct(
        private readonly BillingSettings $settings,
        private readonly BillingAuditLog $audit,
        private readonly BillingNotices $notices,
    ) {}

    public function current(User $user): ?ComplimentaryAccess
    {
        return ComplimentaryAccess::query()->where('user_id', $user->id)->current()
            ->orderByRaw('CASE WHEN expires_at IS NULL THEN 0 ELSE 1 END')->orderByDesc('expires_at')->first();
    }

    public function grant(User $user, ComplimentaryType $type, ?CarbonInterface $expiresAt, string $reason, ?User $actor, ?SubscriptionPlan $plan = null, bool $system = false): ComplimentaryAccess
    {
        $access = ComplimentaryAccess::query()->create([
            'user_id' => $user->id,
            'type' => $type,
            'starts_at' => CarbonImmutable::now(),
            'expires_at' => $type === ComplimentaryType::Lifetime ? null : CarbonImmutable::instance($expiresAt)->utc(),
            'reason' => $reason,
            'granted_by' => $actor?->id,
            'subscription_plan_id' => $plan?->id,
            'system' => $system,
        ]);

        $this->audit->record(BillingAuditType::ComplimentaryGranted, $user, $actor, [
            'type' => $type->value,
            'expires_at' => $access->expires_at?->toIso8601String(),
            'plan' => $plan?->code,
            'reason' => $reason,
            ...($system ? ['system' => true] : []),
        ]);
        $this->notify($user, $access);

        return $access;
    }

    /**
     * Sets how long current access lasts: another expiry date (later or earlier), or lifetime
     * (expiresAt null). Logged as "extended" when the advocate keeps access for longer, otherwise
     * as "changed".
     */
    public function change(ComplimentaryAccess $access, ComplimentaryType $type, ?CarbonInterface $expiresAt, string $reason, ?User $actor, SubscriptionPlan|false|null $plan = false): ComplimentaryAccess
    {
        $previous = ['type' => $access->type->value, 'expires_at' => $access->expires_at?->toIso8601String(), 'plan' => $access->plan?->code];
        $until = $type === ComplimentaryType::Lifetime ? null : CarbonImmutable::instance($expiresAt)->utc();
        $longer = $until === null || ($access->expires_at !== null && $until->gt($access->expires_at));

        $access->forceFill([
            'type' => $type,
            'expires_at' => $until,
            ...($plan === false ? [] : ['subscription_plan_id' => $plan?->id]),
        ])->save();
        if ($plan !== false) {
            $access->setRelation('plan', $plan);
        }

        $this->audit->record($longer ? BillingAuditType::ComplimentaryExtended : BillingAuditType::ComplimentaryChanged, $access->user, $actor, [
            'previous_type' => $previous['type'],
            'previous_expires_at' => $previous['expires_at'],
            'type' => $type->value,
            'expires_at' => $access->expires_at?->toIso8601String(),
            ...($plan === false ? [] : ['previous_plan' => $previous['plan'] ?? 'all', 'plan' => $plan?->code ?? 'all']),
            'reason' => $reason,
            ...($access->system ? ['system' => true] : []),
        ]);
        // Phase 16: every change is a new event (changing back to an earlier date or to lifetime notifies again).
        $this->notify($access->user, $access, ':changed:'.CarbonImmutable::now()->format('Uu'));

        return $access;
    }

    public function revoke(ComplimentaryAccess $access, string $reason, ?User $actor): ComplimentaryAccess
    {
        $access->forceFill([
            'revoked_at' => CarbonImmutable::now(),
            'revoked_by' => $actor?->id,
            'revoke_reason' => $reason,
        ])->save();

        $this->audit->record(BillingAuditType::ComplimentaryRevoked, $access->user, $actor, [
            'type' => $access->type->value,
            'expires_at' => $access->expires_at?->toIso8601String(),
            'reason' => $reason,
            ...($access->system ? ['system' => true] : []),
        ]);
        $this->notices->send($access->user, 'complimentary_revoked', [], "complimentary:{$access->id}:revoked");

        return $access;
    }

    /**
     * Gives revoked access back. The revoked row stays in the history with its revocation; the
     * access that starts now is a new row, linked to it in the audit log.
     */
    public function reactivate(ComplimentaryAccess $revoked, ComplimentaryType $type, ?CarbonInterface $expiresAt, string $reason, User $actor, SubscriptionPlan|false|null $plan = false): ComplimentaryAccess
    {
        $access = ComplimentaryAccess::query()->create([
            'user_id' => $revoked->user_id,
            'type' => $type,
            'starts_at' => CarbonImmutable::now(),
            'expires_at' => $type === ComplimentaryType::Lifetime ? null : CarbonImmutable::instance($expiresAt)->utc(),
            'reason' => $reason,
            'granted_by' => $actor->id,
            'subscription_plan_id' => $plan === false ? $revoked->subscription_plan_id : $plan?->id,
        ]);

        $this->audit->record(BillingAuditType::ComplimentaryReactivated, $revoked->user, $actor, [
            'type' => $type->value,
            'expires_at' => $access->expires_at?->toIso8601String(),
            'revoked_at' => $revoked->revoked_at?->toIso8601String(),
            'reason' => $reason,
        ]);
        $this->notify($revoked->user, $access);

        return $access;
    }

    private function notify(User $user, ComplimentaryAccess $access, string $event = ''): void
    {
        if ($access->expires_at === null) {
            $this->notices->send($user, 'complimentary_lifetime', [], "complimentary:{$access->id}:lifetime{$event}");

            return;
        }

        $this->notices->send($user, 'complimentary_temporary', [
            'date' => $this->settings->displayDate($access->expires_at),
        ], "complimentary:{$access->id}:until:{$access->expires_at->timestamp}{$event}");
    }

    /** @return array<string, mixed> */
    public static function present(ComplimentaryAccess $access): array
    {
        $person = fn (?User $user) => $user === null ? null : ['uuid' => $user->uuid, 'name' => $user->name];

        return [
            'uuid' => $access->uuid,
            'type' => $access->type->value,
            'current' => $access->isCurrent(),
            'revoked' => $access->revoked_at !== null,
            'starts_at' => $access->starts_at->toIso8601String(),
            'expires_at' => $access->expires_at?->toIso8601String(),
            'reason' => $access->reason,
            'granted_by' => $person($access->grantedBy),
            'revoked_at' => $access->revoked_at?->toIso8601String(),
            'revoked_by' => $person($access->revokedBy),
            'revoke_reason' => $access->revoke_reason,
            'created_at' => $access->created_at?->toIso8601String(),
            // Owner decision 2026-12-13: made on the server; the console shows it but cannot change it.
            'system' => (bool) $access->system,
            // Phase 17 D5: null = every feature, no limits.
            'plan' => $access->plan === null ? null : ['uuid' => $access->plan->uuid, 'code' => $access->plan->code, 'name' => $access->plan->localizedName()],
        ];
    }
}
