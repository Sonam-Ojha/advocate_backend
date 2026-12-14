<?php

namespace App\Services\Billing;

use App\Enums\BillingAuditType;
use App\Models\BillingAudit;
use App\Models\User;

/**
 * Writes the billing audit log (Phase 11). Properties are small structured
 * values (plan code, dates, amounts, the reason an admin gave): never
 * translated text, payment details or practice data.
 */
class BillingAuditLog
{
    /**
     * @param  array<string, mixed>  $properties
     */
    public function record(BillingAuditType $type, ?User $subject = null, ?User $actor = null, array $properties = []): BillingAudit
    {
        return BillingAudit::query()->create([
            'user_id' => $subject?->id,
            'actor_id' => $actor?->id,
            'type' => $type,
            'properties' => $properties === [] ? null : $properties,
            'created_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    public static function present(BillingAudit $entry, bool $withPeople = true): array
    {
        $person = fn (?User $user) => $user === null ? null : ['uuid' => $user->uuid, 'name' => $user->name];

        return [
            'uuid' => $entry->uuid,
            'type' => $entry->type->value,
            'properties' => $entry->properties ?? (object) [],
            'created_at' => $entry->created_at?->toIso8601String(),
            ...($withPeople ? [
                'user' => $person($entry->user),
                'actor' => $person($entry->actor),
            ] : []),
        ];
    }
}
