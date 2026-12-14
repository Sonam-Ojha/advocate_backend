<?php

namespace App\Services\Community;

use App\Models\CommunityBookmark;
use App\Models\CommunityCategory;
use App\Models\CommunityComment;
use App\Models\CommunityFollow;
use App\Models\CommunityLike;
use App\Models\CommunityPost;
use App\Models\CommunityPostAttachment;
use App\Models\User;
use App\Services\Messaging\ChatPayloads;
use Illuminate\Support\Collection;

/**
 * API shapes of the community (Phase 14). Authors are shown by name, headline and verified badge
 * (from the platform's verification, as in the Phase 13 network); never a phone or email.
 */
class CommunityPayloads
{
    public function __construct(private readonly ChatPayloads $chat) {}

    /** @return array<string, mixed> */
    public function category(CommunityCategory $category, ?string $locale = null): array
    {
        return [
            'uuid' => $category->uuid,
            'slug' => $category->slug,
            'name' => $category->label($locale),
            'name_en' => $category->name_en,
            'name_hi' => $category->name_hi,
            'position' => $category->position,
            'is_active' => $category->is_active,
        ];
    }

    /**
     * Viewer flags for many posts at once (two queries, not two per post).
     *
     * @param  Collection<int, CommunityPost>  $posts
     * @return array{liked: array<int, bool>, bookmarked: array<int, bool>}
     */
    public function flags(User $viewer, Collection $posts): array
    {
        $ids = $posts->pluck('id');

        return [
            'liked' => CommunityLike::query()->where('user_id', $viewer->id)->where('likeable_type', 'post')->whereIn('likeable_id', $ids)->pluck('likeable_id')->flip()->map(fn () => true)->all(),
            'bookmarked' => CommunityBookmark::query()->where('user_id', $viewer->id)->whereIn('post_id', $ids)->pluck('post_id')->flip()->map(fn () => true)->all(),
        ];
    }

    /**
     * @param  array{liked: array<int, bool>, bookmarked: array<int, bool>}|null  $flags
     * @return array<string, mixed>
     */
    public function post(CommunityPost $post, User $viewer, ?array $flags = null, bool $detail = false): array
    {
        $flags ??= $this->flags($viewer, collect([$post]));

        return [
            'uuid' => $post->uuid,
            'kind' => $post->kind->value,
            'title' => $post->title,
            'body' => $detail ? $post->body : mb_strimwidth($post->body, 0, 400, '…'),
            'truncated' => ! $detail && mb_strlen($post->body) > 400,
            'category' => $this->category($post->category),
            'author' => $this->author($post->author),
            'mine' => $post->author_id === $viewer->id,
            'status' => $post->status,
            'removed_reason' => $post->author_id === $viewer->id ? $post->removed_reason : null,
            'like_count' => $post->like_count,
            'comment_count' => $post->comment_count,
            'bookmark_count' => $post->bookmark_count,
            'liked' => isset($flags['liked'][$post->id]),
            'bookmarked' => isset($flags['bookmarked'][$post->id]),
            'answered' => $post->accepted_comment_id !== null,
            'accepted_comment' => $detail && $post->accepted_comment_id !== null
                ? CommunityComment::query()->whereKey($post->accepted_comment_id)->value('uuid') : null,
            'attachments' => $post->attachments->map(fn (CommunityPostAttachment $a) => [
                'uuid' => $a->uuid, 'kind' => $a->kind, 'name' => $a->original_name, 'extension' => $a->extension,
                'mime_type' => $a->mime_type, 'size_bytes' => $a->size_bytes,
            ])->values()->all(),
            'edited' => $post->edited_at !== null,
            'created_at' => $post->created_at?->toIso8601String(),
            'last_activity_at' => $post->last_activity_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<int, bool>  $liked
     * @return array<string, mixed>
     */
    public function comment(CommunityComment $comment, User $viewer, array $liked = []): array
    {
        return [
            'uuid' => $comment->uuid,
            'parent' => $comment->parent_id !== null ? $comment->parent?->uuid : null,
            'body' => $comment->body,
            'author' => $this->author($comment->author),
            'mine' => $comment->author_id === $viewer->id,
            'like_count' => $comment->like_count,
            'liked' => isset($liked[$comment->id]),
            'edited' => $comment->edited_at !== null,
            'created_at' => $comment->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function author(?User $user): ?array
    {
        if ($user === null) {
            return null;
        }
        $user->loadMissing(['roles', 'networkProfile', 'advocateProfile']);
        $profile = $user->networkProfile;

        return $this->chat->person($user) + [
            'headline' => $profile?->headline,
            'city' => $profile?->city,
            'verified' => $user->advocateProfile?->verification_status?->value === 'verified',
        ];
    }

    /** @return array<string, mixed> */
    public function advocate(User $user, User $viewer): array
    {
        return $this->author($user) + [
            'posts' => CommunityPost::query()->where('author_id', $user->id)->where('status', 'published')->whereNull('deleted_at')->count(),
            'followers' => CommunityFollow::query()->where('followed_id', $user->id)->count(),
            'following' => CommunityFollow::query()->where('follower_id', $user->id)->count(),
            'followed_by_me' => CommunityFollow::query()->where('follower_id', $viewer->id)->where('followed_id', $user->id)->exists(),
            'me' => $user->id === $viewer->id,
        ];
    }
}
