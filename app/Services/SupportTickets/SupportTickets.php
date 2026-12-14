<?php

namespace App\Services\SupportTickets;

use App\Enums\AdminPermission;
use App\Enums\AdminStatus;
use App\Enums\PlatformRole;
use App\Enums\SupportPriority;
use App\Enums\SupportTicketCategory;
use App\Enums\SupportTicketStatus;
use App\Models\PlatformAdmin;
use App\Models\SupportTicket;
use App\Models\SupportTicketEvent;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Services\Admin\AdminAccess;
use App\Services\Admin\AdminNotices;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Support tickets (Phase 16, group C): the only writer of `support_tickets`, their messages, attachments and events.
 * Requesters (advocates, clients) see only their own tickets and never internal notes; admins with `support.view` read and
 * `support.edit` act. Events hold labels and uuids only, never message text. Users are told about admin replies and status
 * changes, assignees about assignments (AdminNotices, category account_updates).
 */
class SupportTickets
{
    public function __construct(
        private readonly SupportTicketFiles $files,
        private readonly AdminAccess $access,
        private readonly AdminNotices $notices,
    ) {}

    /** @return Builder<SupportTicket> the requester's own tickets */
    public function ownedBy(User $user): Builder
    {
        return SupportTicket::query()->where('user_id', $user->id);
    }

    public function findForUser(User $user, string $uuid): SupportTicket
    {
        return $this->ownedBy($user)->where('uuid', $uuid)->firstOrFail();
    }

    /**
     * @param  array{category: string, subject: string, message: string}  $data
     * @param  array<int, UploadedFile>  $files
     */
    public function create(User $user, array $data, array $files): SupportTicket
    {
        return DB::transaction(function () use ($user, $data, $files) {
            $ticket = SupportTicket::query()->create([
                'user_id' => $user->id,
                'requester_role' => $user->hasRole(PlatformRole::Advocate->value) ? PlatformRole::Advocate->value
                    : ($user->hasRole(PlatformRole::Client->value) ? PlatformRole::Client->value : null),
                'category' => SupportTicketCategory::from($data['category']),
                'subject' => trim($data['subject']),
                'status' => SupportTicketStatus::Open,
                'priority' => SupportPriority::Normal,
                'last_activity_at' => now(),
            ]);
            $ticket->refresh();
            $message = $this->addMessage($ticket, $user, 'user', $data['message'], false);
            foreach ($files as $file) {
                $this->files->store($ticket, $message, $file, $user);
            }
            $this->event($ticket, $user, 'user', 'created', ['category' => $ticket->category->value, 'files' => count($files)]);

            return $ticket;
        });
    }

    /** @param  array<int, UploadedFile>  $files */
    public function userReply(SupportTicket $ticket, User $user, string $body, array $files): SupportTicketMessage
    {
        return DB::transaction(function () use ($ticket, $user, $body, $files) {
            $message = $this->addMessage($ticket, $user, 'user', $body, false);
            foreach ($files as $file) {
                $this->files->store($ticket, $message, $file, $user);
            }
            $changes = ['last_activity_at' => now()];
            if ($ticket->status === SupportTicketStatus::WaitingForUser) {
                $changes['status'] = $ticket->assigned_to !== null ? SupportTicketStatus::InProgress : SupportTicketStatus::Open;
            }
            $from = $ticket->status->value;
            $ticket->forceFill($changes)->save();
            $this->event($ticket, $user, 'user', 'user_replied', array_filter([
                'message' => $message->uuid, 'files' => count($files),
                'status_from' => isset($changes['status']) ? $from : null,
                'status_to' => isset($changes['status']) ? $ticket->status->value : null,
            ], fn ($v) => $v !== null));

            return $message;
        });
    }

    public function reopenUntil(SupportTicket $ticket): ?Carbon
    {
        $finishedAt = $ticket->resolved_at ?? $ticket->closed_at;
        if (! $ticket->status->isFinished() || $finishedAt === null) {
            return null;
        }

        return $finishedAt->copy()->addDays((int) config('legalworkspace.content.support.reopen_days', 7));
    }

    public function canReopen(SupportTicket $ticket): bool
    {
        $until = $this->reopenUntil($ticket);

        return $until !== null && $until->isFuture();
    }

    public function canRate(SupportTicket $ticket): bool
    {
        return $ticket->status->isFinished() && $ticket->rated_at === null;
    }

    public function reopenByUser(SupportTicket $ticket, User $user, ?string $body): SupportTicket
    {
        return DB::transaction(function () use ($ticket, $user, $body) {
            $from = $ticket->status->value;
            $ticket->forceFill([
                'status' => $ticket->assigned_to !== null ? SupportTicketStatus::Assigned : SupportTicketStatus::Open,
                'resolved_at' => null,
                'closed_at' => null,
                'last_activity_at' => now(),
            ])->save();
            $message = $body !== null && trim($body) !== '' ? $this->addMessage($ticket, $user, 'user', $body, false) : null;
            $this->event($ticket, $user, 'user', 'reopened', array_filter([
                'status_from' => $from, 'status_to' => $ticket->status->value, 'message' => $message?->uuid,
            ]));

            return $ticket;
        });
    }

    public function rate(SupportTicket $ticket, User $user, int $score, ?string $comment): SupportTicket
    {
        $comment = $comment === null ? null : (trim($comment) === '' ? null : trim($comment));
        $ticket->forceFill(['rating' => $score, 'rating_comment' => $comment, 'rated_at' => now()])->save();
        $this->event($ticket, $user, 'user', 'rated', ['rating' => $score]);

        return $ticket;
    }

    public function adminReply(SupportTicket $ticket, User $admin, string $body, bool $waitingForUser): SupportTicketMessage
    {
        $message = DB::transaction(function () use ($ticket, $admin, $body, $waitingForUser) {
            $message = $this->addMessage($ticket, $admin, 'admin', $body, false);
            $from = $ticket->status;
            $changes = ['last_activity_at' => now()];
            if ($ticket->first_response_at === null) {
                $changes['first_response_at'] = now();
            }
            if ($waitingForUser) {
                $changes += ['status' => SupportTicketStatus::WaitingForUser, 'resolved_at' => null, 'closed_at' => null];
            } elseif (in_array($from, [SupportTicketStatus::Open, SupportTicketStatus::Assigned], true)) {
                $changes['status'] = SupportTicketStatus::InProgress;
            }
            $ticket->forceFill($changes)->save();
            $this->event($ticket, $admin, 'admin', 'admin_replied', array_filter([
                'message' => $message->uuid,
                'status_from' => $ticket->status !== $from ? $from->value : null,
                'status_to' => $ticket->status !== $from ? $ticket->status->value : null,
            ]));

            return $message;
        });
        $ticket->loadMissing('requester');
        if ($ticket->requester !== null) {
            $this->notices->send($ticket->requester, 'support.replied', ['number' => (string) $ticket->number],
                "support:ticket:{$ticket->id}:message:{$message->id}", $this->userLink($ticket));
        }

        return $message;
    }

    public function note(SupportTicket $ticket, User $admin, string $body): SupportTicketMessage
    {
        return DB::transaction(function () use ($ticket, $admin, $body) {
            $message = $this->addMessage($ticket, $admin, 'admin', $body, true);
            $this->event($ticket, $admin, 'admin', 'internal_note', ['message' => $message->uuid]);

            return $message;
        });
    }

    /** Assign, transfer or unassign (null). The assignee must be an active admin holding `support.edit` (the caller checks). */
    public function assign(SupportTicket $ticket, ?User $assignee, User $admin): SupportTicket
    {
        $ticket->loadMissing('assignee');
        $previous = $ticket->assignee;
        if ($previous?->id === $assignee?->id) {
            return $ticket;
        }
        $event = DB::transaction(function () use ($ticket, $assignee, $admin, $previous) {
            $changes = ['assigned_to' => $assignee?->id, 'assigned_at' => $assignee === null ? null : now()];
            if ($assignee !== null && $ticket->status === SupportTicketStatus::Open) {
                $changes['status'] = SupportTicketStatus::Assigned;
            } elseif ($assignee === null && $ticket->status === SupportTicketStatus::Assigned) {
                $changes['status'] = SupportTicketStatus::Open;
            }
            $ticket->forceFill($changes)->save();
            $ticket->setRelation('assignee', $assignee);

            return $this->event($ticket, $admin, 'admin', $assignee === null ? 'unassigned' : ($previous === null ? 'assigned' : 'transferred'), array_filter([
                'from' => $previous?->uuid, 'from_name' => $previous?->name, 'to' => $assignee?->uuid, 'to_name' => $assignee?->name,
            ]));
        });
        if ($assignee !== null && $assignee->id !== $admin->id) {
            $this->notices->send($assignee, 'support.assigned', ['number' => (string) $ticket->number],
                "support:ticket:{$ticket->id}:event:{$event->id}", ['type' => 'admin_support_ticket', 'ticket' => (string) $ticket->uuid]);
        }

        return $ticket;
    }

    public function setPriority(SupportTicket $ticket, SupportPriority $priority, User $admin): SupportTicket
    {
        if ($ticket->priority === $priority) {
            return $ticket;
        }
        $from = $ticket->priority->value;
        $ticket->forceFill(['priority' => $priority])->save();
        $this->event($ticket, $admin, 'admin', 'priority_changed', ['from' => $from, 'to' => $priority->value]);

        return $ticket;
    }

    /** open (reopen) | in_progress | waiting_for_user | resolved | closed; `assigned` comes only from an assignment. */
    public function setStatus(SupportTicket $ticket, SupportTicketStatus $status, User $admin, ?string $reason): SupportTicket
    {
        if ($ticket->status === $status) {
            return $ticket;
        }
        $from = $ticket->status;
        $event = DB::transaction(function () use ($ticket, $status, $admin, $reason, $from) {
            $changes = ['status' => $status, 'last_activity_at' => now()];
            $changes += match ($status) {
                SupportTicketStatus::Resolved => ['resolved_at' => now(), 'closed_at' => null],
                SupportTicketStatus::Closed => ['closed_at' => now()],
                default => ['resolved_at' => null, 'closed_at' => null],
            };
            $ticket->forceFill($changes)->save();

            return $this->event($ticket, $admin, 'admin', $from->isFinished() && ! $status->isFinished() ? 'reopened' : 'status_changed',
                array_filter(['status_from' => $from->value, 'status_to' => $status->value, 'reason' => $reason]));
        });
        $ticket->loadMissing('requester');
        if ($ticket->requester !== null) {
            $this->notices->send($ticket->requester, "support.status_{$status->value}", ['number' => (string) $ticket->number],
                "support:ticket:{$ticket->id}:event:{$event->id}", $this->userLink($ticket));
        }

        return $ticket;
    }

    /** Active admins who may work on tickets (owner, or a role holding `support.edit`), for assignment. */
    public function assignableAdmins(): Collection
    {
        return PlatformAdmin::query()->with(['user', 'role'])->where('status', AdminStatus::Active->value)->get()
            ->filter(fn (PlatformAdmin $a) => $a->user !== null && $a->user->isActive()
                && ($a->isOwner() || in_array(AdminPermission::SupportEdit->value, $a->role?->permissionList() ?? [], true)))
            ->map(fn (PlatformAdmin $a) => $a->user)
            ->values();
    }

    public function canBeAssigned(User $user): bool
    {
        return $user->isActive() && $this->access->can($user, AdminPermission::SupportEdit);
    }

    private function addMessage(SupportTicket $ticket, User $author, string $kind, string $body, bool $internal): SupportTicketMessage
    {
        return SupportTicketMessage::query()->create([
            'support_ticket_id' => $ticket->id,
            'author_id' => $author->id,
            'author_kind' => $kind,
            'is_internal' => $internal,
            'body' => trim($body),
        ]);
    }

    /** @param  array<string, mixed>  $properties */
    private function event(SupportTicket $ticket, ?User $actor, string $kind, string $type, array $properties = []): SupportTicketEvent
    {
        return SupportTicketEvent::query()->create([
            'support_ticket_id' => $ticket->id,
            'actor_id' => $actor?->id,
            'actor_kind' => $kind,
            'type' => $type,
            'properties' => $properties === [] ? null : $properties,
            'created_at' => now(),
        ]);
    }

    /** @return array<string, string> */
    private function userLink(SupportTicket $ticket): array
    {
        return ['type' => 'support_ticket', 'ticket' => (string) $ticket->uuid];
    }
}
