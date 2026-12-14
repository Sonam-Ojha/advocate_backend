<?php

namespace App\Services\Search\Providers;

use App\Enums\ConversationType;
use App\Models\ConversationMember;
use App\Models\LegalCase;
use App\Services\Messaging\ChatPayloads;
use App\Services\Messaging\ConversationAccess;
use App\Services\Preferences\Capabilities;
use App\Services\Search\BaseProvider;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Direct and case conversations the person is an active member of (ConversationAccess), matched
 * on the other people's names or the case title / number; a case thread only while its case is
 * still in scope. Message texts are not searched here (GET /chat/search does that).
 */
class ChatSearch extends BaseProvider
{
    /** @var array<int, string> */
    private array $titles = [];

    public function __construct(
        private readonly ConversationAccess $access,
        private readonly ChatPayloads $payloads,
    ) {}

    public function type(): string
    {
        return 'chats';
    }

    public function roles(): array
    {
        return [Capabilities::ADVOCATE, Capabilities::CLIENT];
    }

    public function available(Capabilities $can): bool
    {
        return $can->feature('messaging');
    }

    public function query(Capabilities $can, string $term): Builder
    {
        $me = $can->user->id;
        $pattern = Like::pattern($term);
        $query = $this->access->memberships($can->user)
            ->join('conversations', 'conversations.id', '=', 'conversation_members.conversation_id')
            ->select('conversation_members.*')
            ->whereIn('conversations.type', [ConversationType::Direct->value, ConversationType::Case->value])
            ->where(function (Builder $w) use ($me, $pattern, $term) {
                $w->whereIn('conversations.id', fn ($sub) => $sub->select('others.conversation_id')->from('conversation_members as others')
                    ->join('users', 'users.id', '=', 'others.user_id')
                    ->where('others.user_id', '!=', $me)->whereNull('others.left_at')
                    ->whereRaw("LOWER(users.name) LIKE ? ESCAPE '!'", [$pattern]))
                    ->orWhereIn('conversations.case_id', LegalCase::query()->select('cases.id')
                        ->where(fn (Builder $c) => $this->orLike($c, ['cases.title', 'cases.case_number'], $term)));
            })
            ->with('conversation.legalCase');
        $this->access->whereCaseThreadsAllowed($query, $can->user);

        return $query
            ->orderByRaw('COALESCE(conversations.last_message_at, conversations.created_at) DESC')
            ->orderByDesc('conversations.id');
    }

    public function prepare(Collection $rows, Capabilities $can): void
    {
        $this->titles = $this->payloads->titles($rows->pluck('conversation'), $can->user);
    }

    public function item(Model $row, Capabilities $can): array
    {
        /** @var ConversationMember $row */
        $conversation = $row->conversation;
        $case = $conversation->type === ConversationType::Case ? $conversation->legalCase : null;

        return $this->make($conversation->uuid, $this->titles[$conversation->id] ?? '', $case?->case_number, [
            'conversation_type' => $conversation->type->value,
            'unread' => (int) $row->unread_count,
            'archived' => $row->archived_at !== null,
            'last_message_at' => $conversation->last_message_at?->toIso8601String(),
        ], ['type' => 'chat', 'conversation' => $conversation->uuid]);
    }
}
