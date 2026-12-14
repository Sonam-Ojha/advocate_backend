<?php

namespace App\Services\Search\Providers;

use App\Enums\ConversationType;
use App\Models\ConversationMember;
use App\Services\Messaging\ConversationAccess;
use App\Services\Preferences\Capabilities;
use App\Services\Search\BaseProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Groups the advocate is an active member of (ConversationAccess), matched on the group name. */
class GroupSearch extends BaseProvider
{
    public function __construct(private readonly ConversationAccess $access) {}

    public function type(): string
    {
        return 'groups';
    }

    public function available(Capabilities $can): bool
    {
        return $can->feature('messaging');
    }

    public function query(Capabilities $can, string $term): Builder
    {
        return $this->access->memberships($can->user)
            ->join('conversations', 'conversations.id', '=', 'conversation_members.conversation_id')
            ->select('conversation_members.*')
            ->where('conversations.type', ConversationType::Group->value)
            ->where(fn (Builder $w) => $this->orLike($w, ['conversations.name'], $term))
            ->with('conversation')
            ->orderByRaw('COALESCE(conversations.last_message_at, conversations.created_at) DESC')
            ->orderByDesc('conversations.id');
    }

    public function item(Model $row, Capabilities $can): array
    {
        /** @var ConversationMember $row */
        $group = $row->conversation;

        return $this->make($group->uuid, (string) $group->name, null, [
            'visibility' => $group->visibility?->value,
            'unread' => (int) $row->unread_count,
            'closed' => $group->isClosed(),
        ], ['type' => 'group', 'group' => $group->uuid]);
    }
}
