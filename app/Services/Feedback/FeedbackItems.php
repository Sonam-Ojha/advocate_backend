<?php

namespace App\Services\Feedback;

use App\Enums\FeedbackCategory;
use App\Enums\FeedbackStatus;
use App\Enums\FeedbackType;
use App\Enums\PlatformRole;
use App\Enums\SupportPriority;
use App\Models\FeedbackEvent;
use App\Models\FeedbackItem;
use App\Models\User;
use App\Services\Admin\AdminNotices;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Feedback and feature requests (Phase 16, group C): the only writer of `feedback_items` and `feedback_events`. Users create
 * and read their own; admins (`feedback.edit`) change status, priority, category, the response shown to the user and an
 * internal note, and link duplicates. Users are told when the status or the response changes. No voting (Phase 18).
 */
class FeedbackItems
{
    public function __construct(private readonly AdminNotices $notices) {}

    /** @return Builder<FeedbackItem> */
    public function ownedBy(User $user): Builder
    {
        return FeedbackItem::query()->where('user_id', $user->id);
    }

    /** @param  array{type: string, category: string, title: string, description: string}  $data */
    public function create(User $user, array $data): FeedbackItem
    {
        return DB::transaction(function () use ($user, $data) {
            $item = FeedbackItem::query()->create([
                'user_id' => $user->id,
                'requester_role' => $user->hasRole(PlatformRole::Advocate->value) ? PlatformRole::Advocate->value
                    : ($user->hasRole(PlatformRole::Client->value) ? PlatformRole::Client->value : null),
                'type' => FeedbackType::from($data['type']),
                'category' => FeedbackCategory::from($data['category']),
                'title' => trim($data['title']),
                'description' => trim($data['description']),
                'status' => FeedbackStatus::New,
                'priority' => SupportPriority::Normal,
            ]);
            $this->event($item, $user, 'created', ['type' => $item->type->value, 'category' => $item->category->value]);

            return $item->refresh();
        });
    }

    /**
     * @param  array{status?: string, priority?: string, category?: string, admin_response?: string|null, internal_note?: string|null}  $data
     * @return array<string, array{from: mixed, to: mixed}> what changed (response and note as "changed" flags, never their text)
     */
    public function update(FeedbackItem $item, array $data, User $admin): array
    {
        $changes = [];
        $notify = null;
        DB::transaction(function () use ($item, $data, $admin, &$changes, &$notify) {
            if (isset($data['status']) && $item->status->value !== $data['status']) {
                $changes['status'] = ['from' => $item->status->value, 'to' => $data['status']];
                $item->status = FeedbackStatus::from($data['status']);
                $item->status_changed_at = now();
                $notify = "feedback.status_{$data['status']}";
            }
            if (isset($data['priority']) && $item->priority->value !== $data['priority']) {
                $changes['priority'] = ['from' => $item->priority->value, 'to' => $data['priority']];
                $item->priority = SupportPriority::from($data['priority']);
            }
            if (isset($data['category']) && $item->category->value !== $data['category']) {
                $changes['category'] = ['from' => $item->category->value, 'to' => $data['category']];
                $item->category = FeedbackCategory::from($data['category']);
            }
            if (array_key_exists('admin_response', $data)) {
                $response = $this->clean($data['admin_response']);
                if ($response !== $item->admin_response) {
                    $changes['admin_response'] = ['from' => $item->admin_response !== null, 'to' => $response !== null];
                    $item->forceFill(['admin_response' => $response, 'responded_at' => $response === null ? null : now(), 'responded_by' => $response === null ? null : $admin->id]);
                    if ($response !== null) {
                        $notify = 'feedback.responded';
                    }
                }
            }
            if (array_key_exists('internal_note', $data)) {
                $note = $this->clean($data['internal_note']);
                if ($note !== $item->internal_note) {
                    $changes['internal_note'] = ['from' => $item->internal_note !== null, 'to' => $note !== null];
                    $item->internal_note = $note;
                }
            }
            if ($changes === []) {
                return;
            }
            $item->save();
            foreach ($changes as $field => $change) {
                $type = match ($field) {
                    'status' => 'status_changed',
                    'priority' => 'priority_changed',
                    'category' => 'category_changed',
                    'admin_response' => $change['to'] ? 'responded' : 'response_removed',
                    default => 'note_updated',
                };
                $properties = in_array($field, ['status', 'priority', 'category'], true) ? $change : [];
                $event = $this->event($item, $admin, $type, $properties);
            }
            $notify = $notify === null ? null : [$notify, $event->id];
        });

        if (is_array($notify)) {
            $item->loadMissing('requester');
            if ($item->requester !== null) {
                $this->notices->send($item->requester, $notify[0], ['title' => mb_strimwidth($item->title, 0, 80, '…')],
                    "feedback:{$item->id}:event:{$notify[1]}", ['type' => 'feedback', 'feedback' => (string) $item->uuid]);
            }
        }

        return $changes;
    }

    /** Link to (or unlink from, with null) the item this one duplicates. Always links to the root item, never to itself. */
    public function markDuplicate(FeedbackItem $item, ?FeedbackItem $of, User $admin): FeedbackItem
    {
        if ($of !== null) {
            $of = $of->duplicate_of_id !== null ? ($of->duplicateOf ?? $of) : $of;
            if ($of->id === $item->id) {
                throw new InvalidArgumentException('duplicate_self');
            }
        }
        $previous = $item->duplicateOf;
        if ($previous?->id === $of?->id) {
            return $item;
        }
        DB::transaction(function () use ($item, $of, $admin, $previous) {
            $item->forceFill(['duplicate_of_id' => $of?->id])->save();
            // Items that pointed at this one now point at the root.
            if ($of !== null) {
                FeedbackItem::query()->where('duplicate_of_id', $item->id)->update(['duplicate_of_id' => $of->id]);
            }
            $item->setRelation('duplicateOf', $of);
            $this->event($item, $admin, $of === null ? 'duplicate_cleared' : 'duplicate_marked', array_filter([
                'from' => $previous?->uuid, 'to' => $of?->uuid,
            ]));
        });

        return $item;
    }

    private function clean(?string $text): ?string
    {
        $text = $text === null ? null : trim($text);

        return $text === '' ? null : $text;
    }

    /** @param  array<string, mixed>  $properties */
    private function event(FeedbackItem $item, ?User $actor, string $type, array $properties = []): FeedbackEvent
    {
        return FeedbackEvent::query()->create([
            'feedback_item_id' => $item->id,
            'actor_id' => $actor?->id,
            'type' => $type,
            'properties' => $properties === [] ? null : $properties,
            'created_at' => now(),
        ]);
    }
}
