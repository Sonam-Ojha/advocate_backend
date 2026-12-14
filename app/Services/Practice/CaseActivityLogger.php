<?php

namespace App\Services\Practice;

use App\Enums\CaseActivityType;
use App\Models\CaseActivity;
use App\Models\LegalCase;
use App\Models\User;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Writes the case timeline. Only structured data is stored
 * (type + properties); the apps phrase each entry in the reader's language.
 */
class CaseActivityLogger
{
    /** Case fields that get their own timeline type when they change. */
    private const TRACKED = [
        'status' => CaseActivityType::StatusChanged,
        'priority' => CaseActivityType::PriorityChanged,
        'next_hearing_date' => CaseActivityType::HearingDateChanged,
    ];

    /**
     * @param  array<string, mixed>  $properties
     */
    public function log(
        LegalCase $case,
        CaseActivityType $type,
        ?User $actor,
        array $properties = [],
        ?bool $clientVisible = null,
        ?string $title = null,
        ?string $description = null,
        ?DateTimeInterface $occurredAt = null,
    ): CaseActivity {
        return $case->activities()->create([
            'actor_id' => $actor?->id,
            'type' => $type,
            'client_visible' => $clientVisible ?? $type->clientVisibleByDefault(),
            'title' => $title,
            'description' => $description,
            'properties' => $properties === [] ? null : $properties,
            'occurred_at' => $occurredAt ?? now(),
        ]);
    }

    /**
     * Records what an update changed: one entry per tracked field, plus one
     * "case_updated" entry listing the other fields.
     *
     * @param  array<string, mixed>  $before  attributes before the update (getOriginal())
     */
    public function logChanges(LegalCase $case, array $before, User $actor): void
    {
        $changed = array_keys($case->getChanges());
        $other = [];

        foreach ($changed as $field) {
            if (in_array($field, ['updated_at', 'archived_at'], true)) {
                continue;
            }
            if (isset(self::TRACKED[$field])) {
                $this->log($case, self::TRACKED[$field], $actor, [
                    'from' => $this->plain($before[$field] ?? null),
                    'to' => $this->plain($case->getAttribute($field)),
                ]);

                continue;
            }
            $other[] = $field;
        }

        if ($other !== []) {
            $this->log($case, CaseActivityType::Updated, $actor, ['fields' => array_values($other)]);
        }
    }

    private function plain(mixed $value): string|int|null
    {
        return match (true) {
            $value instanceof BackedEnum => $value->value,
            $value instanceof Carbon => $value->toDateString(),
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            is_int($value), $value === null => $value,
            default => (string) $value,
        };
    }
}
