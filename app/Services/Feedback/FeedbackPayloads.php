<?php

namespace App\Services\Feedback;

use App\Models\FeedbackEvent;
use App\Models\FeedbackItem;

/**
 * API shapes of feedback items (Phase 16, group C). The requester sees their text, status and the admin response, and only
 * whether the item was merged into another one (never the other person's item). Admins also get the priority, internal note,
 * duplicate link, requester and history.
 */
class FeedbackPayloads
{
    /** @return array<string, mixed> */
    public function forUser(FeedbackItem $f): array
    {
        return [
            'uuid' => $f->uuid,
            'type' => $f->type->value,
            'category' => $f->category->value,
            'title' => $f->title,
            'description' => $f->description,
            'status' => $f->status->value,
            'is_duplicate' => $f->duplicate_of_id !== null,
            'admin_response' => $f->admin_response,
            'responded_at' => $f->responded_at?->toIso8601String(),
            'status_changed_at' => $f->status_changed_at?->toIso8601String(),
            'created_at' => $f->created_at?->toIso8601String(),
            'updated_at' => $f->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function forAdmin(FeedbackItem $f, bool $withHistory = false): array
    {
        $payload = [
            ...$this->forUser($f),
            'priority' => $f->priority->value,
            'internal_note' => $f->internal_note,
            'duplicate_of' => $f->duplicateOf === null ? null : ['uuid' => $f->duplicateOf->uuid, 'title' => $f->duplicateOf->title],
            'duplicates_count' => (int) ($f->duplicates_count ?? 0),
            'requester' => $f->requester === null ? null : [
                'uuid' => $f->requester->uuid, 'name' => $f->requester->name, 'email' => $f->requester->email, 'role' => $f->requester_role,
            ],
        ];
        if ($withHistory) {
            $payload['events'] = $f->events->sortBy('id')->values()->map(fn (FeedbackEvent $e) => [
                'uuid' => $e->uuid,
                'type' => $e->type,
                'actor' => $e->actor === null ? null : ['uuid' => $e->actor->uuid, 'name' => $e->actor->name],
                'properties' => $e->properties ?? (object) [],
                'created_at' => $e->created_at?->toIso8601String(),
            ])->all();
        }

        return $payload;
    }
}
