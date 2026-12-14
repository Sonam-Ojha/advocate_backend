<?php

namespace App\Services\Moderation;

use App\Enums\ConversationType;
use App\Enums\GroupVisibility;
use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use App\Enums\ReportSubject;
use App\Models\ContentReport;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Community\Community;
use App\Services\Messaging\ConversationAccess;
use App\Services\Messaging\Groups;
use App\Support\Api\ApiAbort;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Reports from users (Phase 14). A person can report only what they can see; the report keeps a
 * snapshot of what was reported, so moderators never need to open a private conversation: for a
 * message, that one message's text and file names (not the file, not the rest of the chat).
 */
class Reports
{
    public function __construct(
        private readonly ConversationAccess $access,
        private readonly Community $community,
        private readonly Groups $groups,
    ) {}

    public function create(User $me, ReportSubject $type, string $uuid, ReportReason $reason, ?string $details): ContentReport
    {
        $today = ContentReport::query()->where('reporter_id', $me->id)->where('created_at', '>=', now()->subDay())->count();
        if ($today >= (int) config('legalworkspace.community.daily_reports')) {
            ApiAbort::with(__('moderation.errors.too_many_reports'), 'report_rate_limited', 429);
        }

        [$id, $subjectUser, $snapshot] = $this->resolve($me, $type, $uuid);
        if ($subjectUser?->id === $me->id) {
            ApiAbort::with(__('moderation.errors.own_content'), 'report_own_content', 422);
        }

        try {
            return ContentReport::query()->create([
                'reporter_id' => $me->id,
                'subject_type' => $type,
                'subject_id' => $id,
                'subject_uuid' => $uuid,
                'subject_user_id' => $subjectUser?->id,
                'reason' => $reason,
                'details' => $details !== null ? mb_substr(trim($details), 0, 1000) : null,
                'snapshot' => $snapshot,
                'open_key' => $me->id.':'.$type->value.':'.$id,
            ]);
        } catch (UniqueConstraintViolationException) {
            ApiAbort::with(__('moderation.errors.already_reported'), 'report_duplicate', 409);
        }
    }

    /** @return array{0: int, 1: ?User, 2: array<string, mixed>} */
    private function resolve(User $me, ReportSubject $type, string $uuid): array
    {
        switch ($type) {
            case ReportSubject::Message:
                [$message, $conversation] = $this->access->findMessage($me, $uuid);
                if ($message->isDeleted() || $message->sender === null) {
                    throw (new ModelNotFoundException)->setModel(Conversation::class);
                }

                return [$message->id, $message->sender, [
                    'text' => $message->body,
                    'files' => $message->attachments->pluck('original_name')->all(),
                    'conversation_type' => $conversation->type->value,
                    'group' => $conversation->isGroup() ? $conversation->name : null,
                    'sent_at' => $message->created_at?->toIso8601String(),
                ]];
            case ReportSubject::Post:
                $post = $this->community->find($me, $uuid);

                return [$post->id, $post->author, ['title' => $post->title, 'text' => Str::limit($post->body, 2000)]];
            case ReportSubject::Comment:
                $comment = $this->community->findComment($me, $uuid);

                return [$comment->id, $comment->author, ['text' => $comment->body, 'post' => $comment->post->title]];
            case ReportSubject::Group:
                $group = $this->groups->visibleGroup($me, $uuid);

                return [$group->id, $group->creator, ['name' => $group->name, 'description' => $group->description,
                    'visibility' => $group->visibility?->value]];
            case ReportSubject::User:
            default:
                $user = User::query()->where('uuid', $uuid)->where('status', '!=', 'deactivated')->first();
                // Only people the reporter has met: a shared conversation, or an advocate in the community.
                $met = $user !== null && ($user->hasRole('advocate') || $this->access->memberships($me)
                    ->whereIn('conversation_id', $this->access->memberships($user)->select('conversation_id'))->exists());
                if (! $met) {
                    throw (new ModelNotFoundException)->setModel(User::class);
                }

                return [$user->id, $user, ['name' => $user->name]];
        }
    }

    public static function groupIsPublic(Conversation $conversation): bool
    {
        return $conversation->type === ConversationType::Group && $conversation->visibility === GroupVisibility::PublicGroup;
    }

    public function close(ContentReport $report, User $moderator, ReportStatus $status, ?string $resolution): void
    {
        $report->forceFill([
            'status' => $status, 'handled_by' => $moderator->id, 'handled_at' => now(),
            'resolution' => $resolution !== null ? mb_substr($resolution, 0, 1000) : null, 'open_key' => null,
        ])->save();
    }

    /** Other open reports about the same thing are closed with it. */
    public function closeSiblings(ContentReport $report, User $moderator, ReportStatus $status, ?string $resolution): void
    {
        ContentReport::query()->where('subject_type', $report->subject_type->value)->where('subject_id', $report->subject_id)
            ->where('status', ReportStatus::Open->value)->get()
            ->each(fn (ContentReport $r) => $this->close($r, $moderator, $status, $resolution));
    }
}
