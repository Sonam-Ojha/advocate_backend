<?php

namespace App\Services\Moderation;

use App\Enums\ModerationActionType;
use App\Enums\PlatformRole;
use App\Enums\ReportStatus;
use App\Enums\ReportSubject;
use App\Enums\RestrictionKind;
use App\Enums\UserStatus;
use App\Models\CommunityCategory;
use App\Models\CommunityComment;
use App\Models\CommunityPost;
use App\Models\CommunitySetting;
use App\Models\ContentReport;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ModerationAction;
use App\Models\User;
use App\Models\UserRestriction;
use App\Services\Messaging\ChatNotices;
use App\Services\Messaging\MessageFiles;
use App\Services\Messaging\Realtime;
use App\Support\Api\ApiAbort;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Super Admin moderation (Phase 14, web only). Every action writes a `moderation_actions` row (who,
 * what, why, which report) and tells the person concerned. Moderators act on reports and on public
 * community content; they never browse private conversations (a reported message is removed from
 * the report, without opening the chat).
 */
class Moderation
{
    public function __construct(
        private readonly Reports $reports,
        private readonly Restrictions $restrictions,
        private readonly ChatNotices $notices,
        private readonly MessageFiles $files,
        private readonly Realtime $realtime,
    ) {}

    /**
     * Acts on a report: remove the content, warn, restrict or suspend its author, or dismiss.
     *
     * @param  array{action: string, reason: string, days?: ?int, kind?: ?string}  $data
     */
    public function act(User $moderator, ContentReport $report, array $data): void
    {
        $reason = trim($data['reason']);
        $target = $report->subjectUser;
        DB::transaction(function () use ($moderator, $report, $data, $reason, $target) {
            switch ($data['action']) {
                case 'dismiss':
                    $this->record($moderator, ModerationActionType::DismissReport, $target, $report->subject_type->value, $report->subject_uuid, $reason, $report);
                    $this->reports->closeSiblings($report, $moderator, ReportStatus::Dismissed, $reason);

                    return;
                case 'remove_content':
                    $this->removeSubject($moderator, $report, $reason);
                    break;
                case 'warn':
                    $this->warn($moderator, $this->required($target), $reason, $report);
                    break;
                case 'restrict':
                    $this->restrict($moderator, $this->required($target), RestrictionKind::from($data['kind'] ?? 'community'), $data['days'] ?? null, $reason, $report);
                    break;
                case 'suspend':
                    $this->suspend($moderator, $this->required($target), $data['days'] ?? null, $reason, $report);
                    break;
            }
            $this->reports->closeSiblings($report, $moderator, ReportStatus::Actioned, $reason);
        });
    }

    public function removePost(User $moderator, CommunityPost $post, string $reason, ?ContentReport $report = null): void
    {
        $post->forceFill(['status' => 'removed', 'removed_reason' => $reason, 'removed_by' => $moderator->id, 'removed_at' => now()])->save();
        $this->record($moderator, ModerationActionType::RemoveContent, $post->author, 'post', $post->uuid, $reason, $report);
        $this->notices->community($post->author, 'moderation.content_removed', ['title' => $post->title], 'mod-post:'.$post->id.':'.now()->timestamp,
            ['type' => 'post', 'post' => $post->uuid]);
    }

    public function restorePost(User $moderator, CommunityPost $post, string $reason): void
    {
        $post->forceFill(['status' => 'published', 'removed_reason' => null, 'removed_by' => null, 'removed_at' => null])->save();
        $this->record($moderator, ModerationActionType::RestoreContent, $post->author, 'post', $post->uuid, $reason);
    }

    public function removeComment(User $moderator, CommunityComment $comment, string $reason, ?ContentReport $report = null): void
    {
        if ($comment->status === 'published') {
            $comment->post->decrement('comment_count');
        }
        $comment->forceFill(['status' => 'removed', 'removed_reason' => $reason, 'removed_by' => $moderator->id, 'removed_at' => now()])->save();
        $this->record($moderator, ModerationActionType::RemoveContent, $comment->author, 'comment', $comment->uuid, $reason, $report);
        $this->notices->community($comment->author, 'moderation.comment_removed', ['title' => $comment->post->title],
            'mod-comment:'.$comment->id.':'.now()->timestamp, ['type' => 'post', 'post' => $comment->post->uuid]);
    }

    public function restoreComment(User $moderator, CommunityComment $comment, string $reason): void
    {
        if ($comment->status !== 'published') {
            $comment->post->increment('comment_count');
        }
        $comment->forceFill(['status' => 'published', 'removed_reason' => null, 'removed_by' => null, 'removed_at' => null])->save();
        $this->record($moderator, ModerationActionType::RestoreContent, $comment->author, 'comment', $comment->uuid, $reason);
    }

    public function setGroupClosed(User $moderator, Conversation $group, bool $closed, string $reason, ?ContentReport $report = null): void
    {
        $group->forceFill(['status' => $closed ? 'closed' : 'active'])->save();
        $this->record($moderator, $closed ? ModerationActionType::CloseGroup : ModerationActionType::ReopenGroup, $group->creator, 'group', $group->uuid, $reason, $report);
    }

    public function warn(User $moderator, User $user, string $reason, ?ContentReport $report = null): void
    {
        $this->ensureTarget($moderator, $user);
        $action = $this->record($moderator, ModerationActionType::Warn, $user, null, null, $reason, $report);
        $this->notices->community($user, 'moderation.warning', ['reason' => Str::limit($reason, 200)], 'mod-warn:'.$action->id);
    }

    public function restrict(User $moderator, User $user, RestrictionKind $kind, ?int $days, string $reason, ?ContentReport $report = null): UserRestriction
    {
        if ($kind === RestrictionKind::Suspension) {
            return $this->suspend($moderator, $user, $days, $reason, $report);
        }
        $this->ensureTarget($moderator, $user);
        $restriction = $this->newRestriction($moderator, $user, $kind, $days, $reason);
        $action = $this->record($moderator, ModerationActionType::Restrict, $user, null, null, $reason, $report, ['kind' => $kind->value, 'days' => $days]);
        $this->notices->community($user, 'moderation.restricted_'.$kind->value, ['until' => $restriction->ends_at?->toDateString() ?? '—'], 'mod-restrict:'.$action->id);

        return $restriction;
    }

    /** Suspends the account: it is signed out everywhere and refused until the end date or until lifted. */
    public function suspend(User $moderator, User $user, ?int $days, string $reason, ?ContentReport $report = null): UserRestriction
    {
        $this->ensureTarget($moderator, $user);
        $restriction = $this->newRestriction($moderator, $user, RestrictionKind::Suspension, $days, $reason);
        $user->forceFill(['status' => UserStatus::Suspended])->save();
        $user->tokens()->delete();
        if (config('session.driver') === 'database' && Schema::hasTable((string) config('session.table', 'sessions'))) {
            DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }
        $this->record($moderator, ModerationActionType::Suspend, $user, null, null, $reason, $report, ['days' => $days]);

        return $restriction;
    }

    public function lift(User $moderator, UserRestriction $restriction, string $reason): void
    {
        if ($restriction->lifted_at !== null) {
            return;
        }
        $restriction->forceFill(['lifted_at' => now(), 'lifted_by' => $moderator->id])->save();
        if ($restriction->kind === RestrictionKind::Suspension) {
            $this->restrictions->restoreIfFree($restriction->user);
        }
        $this->record($moderator, ModerationActionType::LiftRestriction, $restriction->user, null, null, $reason, null, ['kind' => $restriction->kind->value]);
    }

    public function guidelines(): CommunitySetting
    {
        return CommunitySetting::query()->first() ?? new CommunitySetting(['guidelines_version' => 0]);
    }

    public function updateGuidelines(User $moderator, ?string $en, ?string $hi): CommunitySetting
    {
        $settings = $this->guidelines();
        $settings->forceFill([
            'guidelines_en' => $en, 'guidelines_hi' => $hi,
            'guidelines_version' => (int) $settings->guidelines_version + 1, 'updated_by' => $moderator->id,
        ])->save();
        $this->record($moderator, ModerationActionType::GuidelinesUpdated, null, null, null, null, null, ['version' => $settings->guidelines_version]);

        return $settings;
    }

    /** @param array{name_en: string, name_hi: string, position?: int, is_active?: bool} $data */
    public function saveCategory(User $moderator, ?CommunityCategory $category, array $data): CommunityCategory
    {
        $isNew = $category === null;
        $category ??= new CommunityCategory(['slug' => $this->slug($data['name_en']), 'position' => (int) CommunityCategory::query()->max('position') + 1]);
        $category->forceFill(array_filter($data, fn ($v) => $v !== null))->save();
        $this->record($moderator, $isNew ? ModerationActionType::CategoryCreated : ModerationActionType::CategoryUpdated, null, 'category', $category->uuid, null, null,
            ['name' => $category->name_en, 'is_active' => $category->is_active]);

        return $category;
    }

    /**
     * Records a moderator decision that has no effect of its own (Phase 16: appeal decisions), so the trail and the
     * moderator activity report stay complete.
     *
     * @param  array<string, mixed>  $properties
     */
    public function note(User $moderator, ModerationActionType $action, ?User $target, ?string $subjectType, ?string $subjectUuid,
        ?string $reason, array $properties = []): ModerationAction
    {
        return $this->record($moderator, $action, $target, $subjectType, $subjectUuid, $reason, null, $properties);
    }

    private function removeSubject(User $moderator, ContentReport $report, string $reason): void
    {
        match ($report->subject_type) {
            ReportSubject::Post => $this->removePost($moderator, CommunityPost::query()->findOrFail($report->subject_id), $reason, $report),
            ReportSubject::Comment => $this->removeComment($moderator, CommunityComment::query()->findOrFail($report->subject_id), $reason, $report),
            ReportSubject::Group => $this->setGroupClosed($moderator, Conversation::query()->findOrFail($report->subject_id), true, $reason, $report),
            ReportSubject::Message => $this->removeMessage($moderator, Message::query()->findOrFail($report->subject_id), $reason, $report),
            ReportSubject::User => ApiAbort::with(__('moderation.errors.nothing_to_remove'), 'nothing_to_remove', 422),
        };
    }

    /** Removes one reported message for everyone, without reading the rest of the conversation. */
    private function removeMessage(User $moderator, Message $message, string $reason, ContentReport $report): void
    {
        $message->attachments->each(fn ($a) => $this->files->delete($a->disk, $a->path));
        $message->attachments()->delete();
        $message->forceFill(['body' => null, 'deleted_at' => now(), 'deleted_by' => $moderator->id, 'pinned_at' => null])->save();
        $this->realtime->conversation($message->conversation, 'message.deleted', ['message' => $message->uuid]);
        $this->record($moderator, ModerationActionType::RemoveContent, $message->sender, 'message', $message->uuid, $reason, $report);
    }

    private function newRestriction(User $moderator, User $user, RestrictionKind $kind, ?int $days, string $reason): UserRestriction
    {
        return UserRestriction::query()->create([
            'user_id' => $user->id, 'kind' => $kind, 'reason' => $reason, 'starts_at' => now(),
            'ends_at' => $days !== null && $days > 0 ? now()->addDays($days) : null, 'created_by' => $moderator->id,
        ]);
    }

    private function ensureTarget(User $moderator, User $user): void
    {
        if ($user->id === $moderator->id || $user->hasRole(PlatformRole::SuperAdmin->value)) {
            ApiAbort::with(__('moderation.errors.protected_account'), 'protected_account', 422);
        }
    }

    private function required(?User $user): User
    {
        return $user ?? ApiAbort::with(__('moderation.errors.no_author'), 'no_author', 422);
    }

    /** @param array<string, mixed> $properties */
    private function record(User $moderator, ModerationActionType $action, ?User $target, ?string $subjectType, ?string $subjectUuid,
        ?string $reason, ?ContentReport $report = null, array $properties = []): ModerationAction
    {
        return ModerationAction::query()->create([
            'moderator_id' => $moderator->id, 'target_user_id' => $target?->id, 'action' => $action,
            'subject_type' => $subjectType, 'subject_uuid' => $subjectUuid, 'report_id' => $report?->id,
            'reason' => $reason !== null ? mb_substr($reason, 0, 1000) : null, 'properties' => $properties ?: null,
        ]);
    }

    private function slug(string $name): string
    {
        $base = Str::slug($name) ?: 'category';
        $slug = $base;
        for ($i = 2; CommunityCategory::query()->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }
}
