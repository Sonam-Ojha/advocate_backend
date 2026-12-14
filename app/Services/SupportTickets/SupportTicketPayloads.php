<?php

namespace App\Services\SupportTickets;

use App\Models\SupportTicket;
use App\Models\SupportTicketAttachment;
use App\Models\SupportTicketEvent;
use App\Models\SupportTicketMessage;

/**
 * API shapes of support tickets (Phase 16, group C). The requester's view never contains internal notes, the priority, the
 * assignee or the event history, and names the support side only as "support". The admin view adds them. Attachments carry a
 * uuid, name, type and size only (files are streamed through the API after the check).
 */
class SupportTicketPayloads
{
    public function __construct(private readonly SupportTickets $tickets) {}

    /** @return array<string, mixed> */
    public function summaryForUser(SupportTicket $t): array
    {
        return [
            'uuid' => $t->uuid,
            'number' => $t->number,
            'category' => $t->category->value,
            'subject' => $t->subject,
            'status' => $t->status->value,
            'created_at' => $t->created_at?->toIso8601String(),
            'last_activity_at' => $t->last_activity_at?->toIso8601String(),
            'resolved_at' => $t->resolved_at?->toIso8601String(),
            'closed_at' => $t->closed_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> with messages (public ones only) */
    public function detailForUser(SupportTicket $t): array
    {
        $messages = $t->messages->where('is_internal', false)->sortBy('id')->values();

        return [
            ...$this->summaryForUser($t),
            'can_reply' => ! $t->status->isFinished(),
            'can_reopen' => $this->tickets->canReopen($t),
            'reopen_until' => $this->tickets->reopenUntil($t)?->toIso8601String(),
            'can_rate' => $this->tickets->canRate($t),
            'rating' => $this->rating($t),
            'messages' => $messages->map(fn (SupportTicketMessage $m) => [
                'uuid' => $m->uuid,
                'author' => $m->author_kind === 'admin' ? 'support' : 'you',
                'body' => $m->body,
                'created_at' => $m->created_at?->toIso8601String(),
                'attachments' => $m->attachments->map(fn (SupportTicketAttachment $a) => $this->attachment($a))->values()->all(),
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function summaryForAdmin(SupportTicket $t): array
    {
        return [
            ...$this->summaryForUser($t),
            'priority' => $t->priority->value,
            'requester' => $t->requester === null ? null : [
                'uuid' => $t->requester->uuid, 'name' => $t->requester->name, 'email' => $t->requester->email, 'role' => $t->requester_role,
            ],
            'assignee' => $t->assignee === null ? null : ['uuid' => $t->assignee->uuid, 'name' => $t->assignee->name],
            'assigned_at' => $t->assigned_at?->toIso8601String(),
            'first_response_at' => $t->first_response_at?->toIso8601String(),
            'rating' => $t->rating,
        ];
    }

    /** @return array<string, mixed> with every message (internal notes flagged) and the event history */
    public function detailForAdmin(SupportTicket $t): array
    {
        return [
            ...$this->summaryForAdmin($t),
            'rating' => $this->rating($t),
            'messages' => $t->messages->sortBy('id')->values()->map(fn (SupportTicketMessage $m) => [
                'uuid' => $m->uuid,
                'internal' => $m->is_internal,
                'author_kind' => $m->author_kind,
                'author' => $m->author === null ? null : ['uuid' => $m->author->uuid, 'name' => $m->author->name],
                'body' => $m->body,
                'created_at' => $m->created_at?->toIso8601String(),
                'attachments' => $m->attachments->map(fn (SupportTicketAttachment $a) => $this->attachment($a))->values()->all(),
            ])->all(),
            'events' => $t->events->sortBy('id')->values()->map(fn (SupportTicketEvent $e) => [
                'uuid' => $e->uuid,
                'type' => $e->type,
                'actor_kind' => $e->actor_kind,
                'actor' => $e->actor === null ? null : ['uuid' => $e->actor->uuid, 'name' => $e->actor->name],
                'properties' => $e->properties ?? (object) [],
                'created_at' => $e->created_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function rating(SupportTicket $t): ?array
    {
        return $t->rated_at === null ? null : [
            'score' => $t->rating,
            'comment' => $t->rating_comment,
            'rated_at' => $t->rated_at->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function attachment(SupportTicketAttachment $a): array
    {
        return [
            'uuid' => $a->uuid,
            'name' => $a->original_name,
            'mime_type' => $a->mime_type,
            'size_bytes' => $a->size_bytes,
            'kind' => str_starts_with($a->mime_type, 'image/') ? 'image' : 'document',
        ];
    }
}
