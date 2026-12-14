<?php

namespace App\Services\Moderation;

use App\Enums\AppealStatus;
use App\Enums\AppealSubject;
use App\Enums\ModerationActionType;
use App\Models\CommunityComment;
use App\Models\CommunityPost;
use App\Models\ModerationAction;
use App\Models\ModerationAppeal;
use App\Models\User;
use App\Models\UserRestriction;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\AdminNotices;
use App\Support\Api\ApiAbort;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Appeals against moderation decisions (Phase 16). A person may appeal only their own active restriction or the
 * moderation action that removed their own post or comment (anything else is 404), one open appeal per subject, a
 * few per day. A moderator decides: an overturn lifts the restriction or restores the content through Moderation
 * (which records it in `moderation_actions`), an uphold keeps it. The appellant is told the decision.
 *
 * Removed chat messages cannot be appealed: their text and files are erased when removed, so nothing could be restored.
 */
class Appeals
{
    /** Content removals that can be reversed (subject types of `remove_content` actions). */
    private const RESTORABLE = ['post', 'comment'];

    public function __construct(
        private readonly Moderation $moderation,
        private readonly AdminAudit $audit,
        private readonly AdminNotices $notices,
    ) {}

    /**
     * What the user can appeal now: active restrictions and removals of their posts / comments that still stand.
     *
     * @return array{restrictions: Collection<int, UserRestriction>, actions: Collection<int, ModerationAction>}
     */
    public function appealable(User $me): array
    {
        $restrictions = UserRestriction::query()->where('user_id', $me->id)->whereNull('lifted_at')
            ->where('starts_at', '<=', now())->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->orderByDesc('id')->get();
        $actions = ModerationAction::query()->where('target_user_id', $me->id)
            ->where('action', ModerationActionType::RemoveContent->value)->whereIn('subject_type', self::RESTORABLE)
            ->orderByDesc('id')->limit(100)->get()
            ->filter(fn (ModerationAction $a) => $this->stillRemoved($a))
            ->unique(fn (ModerationAction $a) => $a->subject_type.':'.$a->subject_uuid)->values();

        return ['restrictions' => $restrictions, 'actions' => $actions];
    }

    public function create(User $me, AppealSubject $type, string $uuid, string $statement): ModerationAppeal
    {
        $since = ModerationAppeal::query()->where('appellant_id', $me->id)->where('created_at', '>=', now()->subDay())->count();
        if ($since >= (int) config('legalworkspace.community_admin.appeals_per_day', 5)) {
            ApiAbort::with(__('appeals.errors.too_many'), 'appeal_rate_limited', 429);
        }

        [$restriction, $action] = $this->subject($me, $type, $uuid);

        try {
            return ModerationAppeal::query()->create([
                'appellant_id' => $me->id,
                'subject_type' => $type,
                'restriction_id' => $restriction?->id,
                'moderation_action_id' => $action?->id,
                'subject_uuid' => $uuid,
                'statement' => mb_substr(trim($statement), 0, 2000),
                'status' => AppealStatus::Pending,
                'open_key' => $this->openKey($type, $restriction, $action),
            ]);
        } catch (UniqueConstraintViolationException) {
            ApiAbort::with(__('appeals.errors.already_open'), 'appeal_duplicate', 409);
        }
    }

    public function withdraw(User $me, ModerationAppeal $appeal): ModerationAppeal
    {
        if (! $appeal->isPending()) {
            ApiAbort::with(__('appeals.errors.closed'), 'appeal_closed', 409);
        }
        $appeal->forceFill(['status' => AppealStatus::Withdrawn, 'withdrawn_at' => now(), 'open_key' => null])->save();

        return $appeal;
    }

    /** A moderator's decision. Overturning lifts the restriction or restores the content; the appellant is notified. */
    public function decide(User $moderator, ModerationAppeal $appeal, AppealStatus $decision, string $reason): ModerationAppeal
    {
        if (! $appeal->isPending()) {
            ApiAbort::with(__('admin_moderation.errors.appeal_closed'), 'appeal_closed', 409);
        }
        if ($appeal->appellant_id === $moderator->id) {
            ApiAbort::with(__('admin_moderation.errors.own_appeal'), 'own_appeal', 422);
        }
        $reason = trim($reason);

        DB::transaction(function () use ($moderator, $appeal, $decision, $reason) {
            if ($decision === AppealStatus::Overturned) {
                $this->overturn($moderator, $appeal, $reason);
            }
            $appeal->forceFill([
                'status' => $decision, 'decided_by' => $moderator->id, 'decided_at' => now(),
                'decision_reason' => mb_substr($reason, 0, 1000), 'open_key' => null,
            ])->save();
            $this->moderation->note($moderator,
                $decision === AppealStatus::Overturned ? ModerationActionType::AppealOverturned : ModerationActionType::AppealUpheld,
                $appeal->appellant, $appeal->subject_type->value, $appeal->subject_uuid, $reason, ['appeal' => $appeal->uuid]);
        });

        $this->audit->record('moderation.appeal.'.$decision->value, 'moderation', ['type' => 'appeal', 'uuid' => $appeal->uuid],
            ['status' => AppealStatus::Pending->value], ['status' => $decision->value, 'subject_type' => $appeal->subject_type->value], $reason);
        if ($appeal->appellant !== null) {
            $this->notices->send($appeal->appellant, 'appeals.'.$decision->value, [], "appeal:{$appeal->id}:{$decision->value}",
                ['type' => 'appeal', 'appeal' => (string) $appeal->uuid]);
        }

        return $appeal->refresh();
    }

    /**
     * The appellant's own subject, or 404 (never reveal whether someone else's restriction or action exists).
     *
     * @return array{0: ?UserRestriction, 1: ?ModerationAction}
     */
    private function subject(User $me, AppealSubject $type, string $uuid): array
    {
        if ($type === AppealSubject::Restriction) {
            $restriction = UserRestriction::query()->where('uuid', $uuid)->where('user_id', $me->id)->firstOrFail();
            // In force now (UserRestriction::isActive() wants a start strictly in the past).
            if ($restriction->lifted_at !== null || $restriction->starts_at->isFuture() || ($restriction->ends_at !== null && ! $restriction->ends_at->isFuture())) {
                ApiAbort::with(__('appeals.errors.not_active'), 'appeal_not_available', 422);
            }

            return [$restriction, null];
        }

        $action = ModerationAction::query()->where('uuid', $uuid)->where('target_user_id', $me->id)
            ->where('action', ModerationActionType::RemoveContent->value)->first();
        if ($action === null) {
            throw (new ModelNotFoundException)->setModel(ModerationAction::class);
        }
        if (! in_array($action->subject_type, self::RESTORABLE, true) || ! $this->stillRemoved($action)) {
            ApiAbort::with(__('appeals.errors.not_active'), 'appeal_not_available', 422);
        }

        return [null, $action];
    }

    /** One open appeal per subject: a removal is keyed by the content, so two actions on the same post share it. */
    private function openKey(AppealSubject $type, ?UserRestriction $restriction, ?ModerationAction $action): string
    {
        return $type === AppealSubject::Restriction
            ? 'restriction:'.$restriction?->id
            : 'content:'.$action?->subject_type.':'.$action?->subject_uuid;
    }

    private function stillRemoved(ModerationAction $action): bool
    {
        return match ($action->subject_type) {
            'post' => CommunityPost::query()->where('uuid', $action->subject_uuid)->whereNull('deleted_at')->where('status', 'removed')->exists(),
            'comment' => CommunityComment::query()->where('uuid', $action->subject_uuid)->whereNull('deleted_at')->where('status', 'removed')->exists(),
            default => false,
        };
    }

    private function overturn(User $moderator, ModerationAppeal $appeal, string $reason): void
    {
        if ($appeal->subject_type === AppealSubject::Restriction) {
            $restriction = $appeal->restriction ?? ApiAbort::with(__('admin_moderation.errors.subject_gone'), 'appeal_subject_gone', 422);
            // A Super Admin can never be moderated, so their restrictions cannot exist; lift() is safe for everyone else.
            $this->moderation->lift($moderator, $restriction, $reason);

            return;
        }

        $action = $appeal->action ?? ApiAbort::with(__('admin_moderation.errors.subject_gone'), 'appeal_subject_gone', 422);
        match ($action->subject_type) {
            'post' => $this->moderation->restorePost($moderator,
                CommunityPost::query()->where('uuid', $action->subject_uuid)->whereNull('deleted_at')->first()
                    ?? ApiAbort::with(__('admin_moderation.errors.subject_gone'), 'appeal_subject_gone', 422), $reason),
            'comment' => $this->moderation->restoreComment($moderator,
                CommunityComment::query()->where('uuid', $action->subject_uuid)->whereNull('deleted_at')->first()
                    ?? ApiAbort::with(__('admin_moderation.errors.subject_gone'), 'appeal_subject_gone', 422), $reason),
            default => ApiAbort::with(__('admin_moderation.errors.subject_gone'), 'appeal_subject_gone', 422),
        };
    }
}
