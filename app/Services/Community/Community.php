<?php

namespace App\Services\Community;

use App\Enums\PlatformRole;
use App\Enums\PostKind;
use App\Enums\RestrictionKind;
use App\Models\CommunityBookmark;
use App\Models\CommunityCategory;
use App\Models\CommunityComment;
use App\Models\CommunityFollow;
use App\Models\CommunityLike;
use App\Models\CommunityPost;
use App\Models\CommunityPostAttachment;
use App\Models\User;
use App\Services\Messaging\ChatNotices;
use App\Services\Messaging\MessageFiles;
use App\Services\Moderation\Restrictions;
use App\Support\Api\ApiAbort;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * The advocate community (Phase 14): posts (discussion, question, knowledge), comments with one level
 * of replies, likes, bookmarks, follows, accepted answers, trending. Advocates only. Removed posts
 * and comments stay for moderation history but are shown to nobody except their author.
 */
class Community
{
    public function __construct(
        private readonly CommunityGuard $guard,
        private readonly MessageFiles $files,
        private readonly Restrictions $restrictions,
        private readonly ChatNotices $notices,
    ) {}

    /** @param array{category?: ?string, kind?: ?string, q?: ?string, author?: ?string, scope?: ?string, sort?: ?string} $filters */
    public function feed(User $me, array $filters): Builder
    {
        $query = CommunityPost::query()->whereNull('deleted_at')
            ->with(['author.roles', 'author.networkProfile', 'author.advocateProfile', 'category', 'attachments']);

        if (($filters['scope'] ?? null) === 'mine') {
            $query->where('author_id', $me->id);
        } else {
            $query->where('status', 'published');
        }
        match ($filters['scope'] ?? null) {
            'following' => $query->whereIn('author_id', CommunityFollow::query()->select('followed_id')->where('follower_id', $me->id)),
            'bookmarked' => $query->whereIn('id', CommunityBookmark::query()->select('post_id')->where('user_id', $me->id)),
            default => null,
        };
        if (! empty($filters['category'])) {
            $query->whereIn('category_id', CommunityCategory::query()->select('id')->where('slug', $filters['category']));
        }
        if (! empty($filters['kind'])) {
            $query->where('kind', $filters['kind']);
        }
        if (! empty($filters['author'])) {
            $query->whereIn('author_id', User::query()->select('id')->where('uuid', $filters['author']));
        }
        if (! empty($filters['q'])) {
            $like = '%'.addcslashes(mb_strtolower(trim($filters['q'])), '%_\\').'%';
            $query->where(fn ($q) => $q->whereRaw('LOWER(title) LIKE ?', [$like])->orWhereRaw('LOWER(body) LIKE ?', [$like]));
        }

        return match ($filters['sort'] ?? 'latest') {
            'trending' => $query->where('last_activity_at', '>=', now()->subDays((int) config('legalworkspace.community.trending_days')))
                ->orderByRaw('(like_count + 2 * comment_count + bookmark_count) DESC')->orderByDesc('last_activity_at'),
            'top' => $query->orderByRaw('(like_count + 2 * comment_count + bookmark_count) DESC')->orderByDesc('id'),
            default => $query->orderByDesc('id'),
        };
    }

    public function find(User $me, string $uuid): CommunityPost
    {
        $post = CommunityPost::query()->where('uuid', $uuid)->whereNull('deleted_at')->first();
        if ($post === null || ($post->status !== 'published' && $post->author_id !== $me->id)) {
            throw (new ModelNotFoundException)->setModel(CommunityPost::class);
        }

        return $post;
    }

    /**
     * @param  array{category: string, kind: string, title: string, body: string}  $data
     * @param  array<int, UploadedFile>  $uploads
     */
    public function create(User $me, array $data, array $uploads): CommunityPost
    {
        $this->ensureCanWrite($me);
        $recent = CommunityPost::query()->where('author_id', $me->id)->where('created_at', '>=', now()->subHour())->count();
        if ($recent >= (int) config('legalworkspace.community.hourly_posts')) {
            ApiAbort::with(__('community.errors.too_many'), 'community_rate_limited', 429);
        }
        [$title, $body] = $this->text($data['title'], $data['body']);
        $category = CommunityCategory::query()->where('slug', $data['category'])->where('is_active', true)->firstOrFail();

        return DB::transaction(function () use ($me, $data, $title, $body, $category, $uploads) {
            $post = CommunityPost::query()->create([
                'author_id' => $me->id, 'category_id' => $category->id, 'kind' => PostKind::from($data['kind']),
                'title' => $title, 'body' => $body, 'last_activity_at' => now(),
            ]);
            foreach ($uploads as $upload) {
                $post->attachments()->create(array_diff_key($this->files->store($upload, 'community/'.$post->uuid), []));
            }

            return $post;
        });
    }

    /** @param array{category?: string, kind?: string, title?: string, body?: string} $data */
    public function update(User $me, CommunityPost $post, array $data): CommunityPost
    {
        $this->ensureAuthor($me, $post->author_id);
        $this->ensureCanWrite($me);
        [$title, $body] = $this->text($data['title'] ?? $post->title, $data['body'] ?? $post->body);
        $changes = ['title' => $title, 'body' => $body, 'edited_at' => now()];
        if (isset($data['category'])) {
            $changes['category_id'] = CommunityCategory::query()->where('slug', $data['category'])->where('is_active', true)->firstOrFail()->id;
        }
        if (isset($data['kind'])) {
            $changes['kind'] = PostKind::from($data['kind']);
        }
        $post->forceFill($changes)->save();

        return $post;
    }

    public function delete(User $me, CommunityPost $post): void
    {
        $this->ensureAuthor($me, $post->author_id);
        $post->attachments->each(fn (CommunityPostAttachment $a) => $this->files->delete($a->disk, $a->path));
        $post->attachments()->delete();
        $post->forceFill(['deleted_at' => now()])->save();
    }

    /** @return array{liked: bool, count: int} */
    public function like(User $me, string $type, int $id, bool $like): array
    {
        $exists = CommunityLike::query()->where('likeable_type', $type)->where('likeable_id', $id)->where('user_id', $me->id)->exists();
        $model = $type === 'post' ? CommunityPost::query()->findOrFail($id) : CommunityComment::query()->findOrFail($id);
        if ($like && ! $exists) {
            CommunityLike::query()->insertOrIgnore(['user_id' => $me->id, 'likeable_type' => $type, 'likeable_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
            $model->increment('like_count');
            if ($model instanceof CommunityPost) {
                $model->forceFill(['last_activity_at' => now()])->save();
            }
        } elseif (! $like && $exists) {
            CommunityLike::query()->where('likeable_type', $type)->where('likeable_id', $id)->where('user_id', $me->id)->delete();
            $model->decrement('like_count');
        }

        return ['liked' => $like, 'count' => (int) $model->refresh()->like_count];
    }

    public function bookmark(User $me, CommunityPost $post, bool $on): bool
    {
        $exists = CommunityBookmark::query()->where('user_id', $me->id)->where('post_id', $post->id)->exists();
        if ($on && ! $exists) {
            CommunityBookmark::query()->insertOrIgnore(['user_id' => $me->id, 'post_id' => $post->id, 'created_at' => now(), 'updated_at' => now()]);
            $post->increment('bookmark_count');
        } elseif (! $on && $exists) {
            CommunityBookmark::query()->where('user_id', $me->id)->where('post_id', $post->id)->delete();
            $post->decrement('bookmark_count');
        }

        return $on;
    }

    /** @return Builder<CommunityComment> visible comments of a post, oldest first (replies included) */
    public function comments(CommunityPost $post): Builder
    {
        return $post->comments()->getQuery()->whereNull('deleted_at')->where('status', 'published')
            ->with(['author.roles', 'author.networkProfile', 'author.advocateProfile'])->orderBy('id');
    }

    public function comment(User $me, CommunityPost $post, string $body, ?string $parentUuid): CommunityComment
    {
        $this->ensureCanWrite($me);
        if ($post->status !== 'published') {
            ApiAbort::with(__('community.errors.post_closed'), 'post_not_open', 409);
        }
        $recent = CommunityComment::query()->where('author_id', $me->id)->where('created_at', '>=', now()->subHour())->count();
        if ($recent >= (int) config('legalworkspace.community.hourly_comments')) {
            ApiAbort::with(__('community.errors.too_many'), 'community_rate_limited', 429);
        }
        $clean = $this->guard->clean($body, (int) config('legalworkspace.community.max_comment'))
            ?? ApiAbort::with(__('community.errors.empty'), 'community_empty', 422);
        $this->guard->check($clean);

        $parent = null;
        if ($parentUuid !== null) {
            $parent = $post->comments()->where('uuid', $parentUuid)->whereNull('deleted_at')->where('status', 'published')->first()
                ?? ApiAbort::with(__('community.errors.comment_missing'), 'comment_not_found', 422);
            // One level of replies: a reply to a reply joins the same thread.
            $parent = $parent->parent_id !== null ? $parent->parent : $parent;
        }

        $comment = DB::transaction(function () use ($me, $post, $clean, $parent) {
            $comment = $post->comments()->create(['author_id' => $me->id, 'parent_id' => $parent?->id, 'body' => $clean]);
            $post->increment('comment_count');
            $post->forceFill(['last_activity_at' => now()])->save();

            return $comment;
        });

        $notify = $parent !== null ? $parent->author : $post->author;
        if ($notify !== null && $notify->id !== $me->id) {
            $this->notices->community($notify, $parent !== null ? 'community.reply' : 'community.comment',
                ['name' => $me->name, 'title' => $post->title], 'community-comment:'.$comment->id, ['type' => 'post', 'post' => $post->uuid]);
        }

        return $comment;
    }

    public function updateComment(User $me, CommunityComment $comment, string $body): CommunityComment
    {
        $this->ensureAuthor($me, $comment->author_id);
        $this->ensureCanWrite($me);
        $clean = $this->guard->clean($body, (int) config('legalworkspace.community.max_comment'))
            ?? ApiAbort::with(__('community.errors.empty'), 'community_empty', 422);
        $this->guard->check($clean);
        $comment->forceFill(['body' => $clean, 'edited_at' => now()])->save();

        return $comment;
    }

    public function deleteComment(User $me, CommunityComment $comment): void
    {
        $this->ensureAuthor($me, $comment->author_id);
        DB::transaction(function () use ($comment) {
            $comment->forceFill(['deleted_at' => now()])->save();
            $comment->post->decrement('comment_count');
            if ($comment->post->accepted_comment_id === $comment->id) {
                $comment->post->forceFill(['accepted_comment_id' => null])->save();
            }
        });
    }

    public function findComment(User $me, string $uuid): CommunityComment
    {
        $comment = CommunityComment::query()->where('uuid', $uuid)->whereNull('deleted_at')->first();
        if ($comment === null || ($comment->status !== 'published' && $comment->author_id !== $me->id)) {
            throw (new ModelNotFoundException)->setModel(CommunityComment::class);
        }
        $this->find($me, $comment->post->uuid);

        return $comment;
    }

    /** The question's author marks the answer that helped (or clears it). */
    public function accept(User $me, CommunityPost $post, ?CommunityComment $comment): CommunityPost
    {
        $this->ensureAuthor($me, $post->author_id);
        if ($post->kind !== PostKind::Question || ($comment !== null && $comment->post_id !== $post->id)) {
            ApiAbort::with(__('community.errors.not_a_question'), 'not_a_question', 422);
        }
        $post->forceFill(['accepted_comment_id' => $comment?->id])->save();
        if ($comment !== null && $comment->author_id !== $me->id) {
            $this->notices->community($comment->author, 'community.answer_accepted', ['title' => $post->title],
                'community-accepted:'.$comment->id, ['type' => 'post', 'post' => $post->uuid]);
        }

        return $post;
    }

    public function follow(User $me, User $advocate, bool $on): bool
    {
        if ($advocate->id === $me->id || ! $advocate->hasRole(PlatformRole::Advocate->value)) {
            throw (new ModelNotFoundException)->setModel(User::class);
        }
        if ($on) {
            $added = CommunityFollow::query()->insertOrIgnore(['follower_id' => $me->id, 'followed_id' => $advocate->id, 'created_at' => now(), 'updated_at' => now()]);
            if ($added > 0) {
                $this->notices->community($advocate, 'community.follow', ['name' => $me->name], 'community-follow:'.$me->id.':'.$advocate->id,
                    ['type' => 'advocate', 'advocate' => $me->uuid]);
            }
        } else {
            CommunityFollow::query()->where('follower_id', $me->id)->where('followed_id', $advocate->id)->delete();
        }

        return $on;
    }

    /** An advocate visible in the community (author pages, follow). */
    public function advocate(string $uuid): User
    {
        return User::query()->where('uuid', $uuid)->where('status', 'active')->role(PlatformRole::Advocate->value)->firstOrFail();
    }

    private function ensureCanWrite(User $me): void
    {
        $this->restrictions->ensureAllowed($me, RestrictionKind::Community);
    }

    private function ensureAuthor(User $me, int $authorId): void
    {
        if ($authorId !== $me->id) {
            ApiAbort::with(__('community.errors.not_author'), 'not_author', 403);
        }
    }

    /** @return array{0: string, 1: string} */
    private function text(string $title, string $body): array
    {
        $title = $this->guard->clean($title, (int) config('legalworkspace.community.max_title'));
        $body = $this->guard->clean($body, (int) config('legalworkspace.community.max_body'));
        if ($title === null || $body === null || mb_strlen($title) < 5) {
            ApiAbort::with(__('community.errors.empty'), 'community_empty', 422);
        }
        $this->guard->check($title, $body);

        return [$title, $body];
    }
}
