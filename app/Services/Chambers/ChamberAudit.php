<?php

namespace App\Services\Chambers;

use App\Enums\ChamberActivityType;
use App\Models\ChamberActivity;
use App\Models\Organization;
use App\Models\User;

/**
 * Writes the chamber audit log (chamber_activities). Only keys and values go
 * in: types, uuids, the subject's label at the time and key/value
 * properties, never translated text or contact details in full.
 */
class ChamberAudit
{
    /**
     * @param  array{type: string, uuid: string, label?: string|null}|null  $subject
     * @param  array<string, mixed>  $properties
     */
    public function log(
        Organization $organization,
        ChamberActivityType $type,
        ?User $actor,
        ?User $subjectUser = null,
        ?array $subject = null,
        array $properties = [],
    ): ChamberActivity {
        return ChamberActivity::query()->create([
            'organization_id' => $organization->id,
            'actor_id' => $actor?->id,
            'subject_user_id' => $subjectUser?->id,
            'type' => $type,
            'subject_type' => $subject['type'] ?? null,
            'subject_uuid' => $subject['uuid'] ?? null,
            'subject_label' => isset($subject['label']) ? mb_substr((string) $subject['label'], 0, 255) : null,
            'properties' => $properties === [] ? null : $properties,
        ]);
    }
}
