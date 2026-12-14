<?php

namespace App\Services\Finance;

use App\Enums\FinanceAuditType;
use App\Models\FinanceAudit;
use App\Models\Organization;
use App\Models\User;

/**
 * Append-only audit of money operations (Phase 13): {type, properties} with
 * amounts and numbers, never translated text. Written for every fee, payment,
 * entry, settings change, export and reminder.
 */
class FinanceAuditLog
{
    /** @param  array<string, mixed>  $properties */
    public function record(Organization $organization, ?User $actor, FinanceAuditType $type, ?string $subjectType = null, ?string $subjectUuid = null, array $properties = []): FinanceAudit
    {
        $audit = new FinanceAudit;
        $audit->forceFill([
            'organization_id' => $organization->id,
            'actor_id' => $actor?->id,
            'type' => $type,
            'subject_type' => $subjectType,
            'subject_uuid' => $subjectUuid,
            'properties' => $properties === [] ? null : $properties,
        ])->save();

        return $audit;
    }

    public function present(FinanceAudit $audit): array
    {
        return [
            'uuid' => $audit->uuid,
            'type' => $audit->type->value,
            'subject_type' => $audit->subject_type,
            'subject_uuid' => $audit->subject_uuid,
            'properties' => $audit->properties ?? [],
            'actor' => $audit->actor?->name,
            'at' => $audit->created_at?->toIso8601String(),
        ];
    }
}
