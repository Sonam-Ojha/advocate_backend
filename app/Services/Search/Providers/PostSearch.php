<?php

namespace App\Services\Search\Providers;

use App\Models\CommunityPost;
use App\Services\Preferences\Capabilities;
use App\Services\Search\BaseProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Published community posts (the community feed), matched on title and text. Advocates only. */
class PostSearch extends BaseProvider
{
    public function type(): string
    {
        return 'posts';
    }

    public function available(Capabilities $can): bool
    {
        return $can->feature('community');
    }

    public function query(Capabilities $can, string $term): Builder
    {
        return CommunityPost::query()
            ->whereNull('community_posts.deleted_at')
            ->where('community_posts.status', 'published')
            ->where(fn (Builder $w) => $this->orLike($w, ['community_posts.title', 'community_posts.body'], $term))
            ->with(['category', 'author'])
            ->orderByDesc('community_posts.id');
    }

    public function item(Model $row, Capabilities $can): array
    {
        /** @var CommunityPost $row */
        return $this->make($row->uuid, (string) $row->title, $row->category?->label(app()->getLocale()), [
            'kind' => $row->kind->value,
            'author' => $row->author?->name,
            'comment_count' => (int) $row->comment_count,
            'answered' => $row->accepted_comment_id !== null,
            'created_at' => $row->created_at?->toIso8601String(),
        ], ['type' => 'post', 'post' => $row->uuid]);
    }
}
