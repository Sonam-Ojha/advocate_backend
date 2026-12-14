<?php

namespace App\Http\Controllers\Api\V1\Chat;

use App\Http\Controllers\Controller;
use App\Models\ConversationMember;
use App\Models\MessageAttachment;
use App\Models\User;
use App\Services\Messaging\ChatPayloads;
use App\Services\Messaging\Contacts;
use App\Services\Messaging\ConversationAccess;
use App\Services\Messaging\Conversations;
use App\Services\Messaging\Messages;
use App\Services\Messaging\Presence;
use App\Services\Messaging\Realtime;
use App\Services\Practice\ClientPortalAccess;
use App\Services\Practice\PracticeAccess;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Conversations of the signed-in person (Phase 14, docs/MESSAGING_AND_COMMUNITY.md): inbox, opening
 * a direct or case conversation, own settings (pin, mute, archive), read / delivered receipts,
 * typing, presence and the media library. Out of scope = 404.
 */
class ConversationController extends Controller
{
    public function __construct(
        private readonly ConversationAccess $access,
        private readonly Conversations $conversations,
        private readonly Messages $messages,
        private readonly ChatPayloads $payloads,
        private readonly Contacts $contacts,
        private readonly Presence $presence,
        private readonly Realtime $realtime,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'filter' => ['nullable', Rule::in(['all', 'unread', 'direct', 'case', 'group', 'archived'])],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $me = $request->user();
        $this->presence->touch($me);
        $page = $this->conversations->inbox($me, $data['filter'] ?? 'all', $data['q'] ?? null)->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (ConversationMember $member) => $this->payloads->conversation($member, $me)),
            'unread' => $this->conversations->unread($me),
        ]);
    }

    public function unread(Request $request): JsonResponse
    {
        return ApiResponse::success($this->conversations->unread($request->user()));
    }

    public function contacts(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $me = $request->user();

        return ApiResponse::success(['items' => $this->contacts->list($me, $data['q'] ?? null)
            ->map(fn (array $row) => $this->payloads->person($row['user'], $me) + ['relation' => $row['relation']])->values()]);
    }

    public function direct(Request $request): JsonResponse
    {
        $data = $request->validate(['user' => ['required', 'uuid']]);
        $me = $request->user();
        $other = User::query()->where('uuid', $data['user'])->firstOrFail();
        $member = $this->conversations->direct($me, $other);

        return ApiResponse::success($this->payloads->conversation($member->load('conversation'), $me));
    }

    /** The case thread, for an advocate who can open the case in the selected practice. */
    public function forCase(Request $request, PracticeAccess $practice, string $case): JsonResponse
    {
        $me = $request->user();
        $legalCase = $practice->findCase($practice->context($me), $case);
        $member = $this->conversations->forCase($me, $legalCase);

        return ApiResponse::success($this->payloads->conversation($member->load('conversation'), $me));
    }

    /** The case thread, for a client of the case. */
    public function forMyCase(Request $request, ClientPortalAccess $portal, string $case): JsonResponse
    {
        $me = $request->user();
        $member = $this->conversations->forCase($me, $portal->findCase($me, $case));

        return ApiResponse::success($this->payloads->conversation($member->load('conversation'), $me));
    }

    public function show(Request $request, string $conversation): JsonResponse
    {
        $me = $request->user();
        [$model, $member] = $this->access->find($me, $conversation);
        $this->presence->touch($me);
        $members = $model->activeMembers()->with('user.roles')->orderBy('joined_at')->get();

        return ApiResponse::success($this->payloads->conversation($member, $me, $members) + [
            'members' => $members->map(fn (ConversationMember $m) => $this->payloads->person($m->user, $me, true) + ['member_role' => $m->role->value])->values(),
            'pinned_messages' => $model->messages()->whereNotNull('pinned_at')->whereNull('deleted_at')->with(Messages::WITH)->orderByDesc('pinned_at')->limit(20)->get()
                ->map(fn ($m) => $this->payloads->message($m))->values(),
            'can' => [
                'send' => ! $model->isClosed() && (! $model->isGroup() || $model->posting?->value !== 'admins' || $member->isAdmin()),
                'manage' => $model->isGroup() && $member->isAdmin(),
                'pin' => ! $model->isGroup() || $member->isAdmin(),
            ],
            'blocked' => $model->type->value === 'direct' && ($other = $members->firstWhere('user_id', '!=', $me->id)?->user) !== null
                && $this->contacts->blocked($me, $other),
        ]);
    }

    public function settings(Request $request, string $conversation): JsonResponse
    {
        $data = $request->validate([
            'pinned' => ['sometimes', 'boolean'],
            'archived' => ['sometimes', 'boolean'],
            'mute' => ['sometimes', 'nullable', Rule::in(['8h', '1w', 'always'])],
        ]);
        $me = $request->user();
        [, $member] = $this->access->find($me, $conversation);
        $member = $this->conversations->settings($member, $data);

        return ApiResponse::success($this->payloads->conversation($member->load('conversation'), $me));
    }

    public function read(Request $request, string $conversation): JsonResponse
    {
        $data = $request->validate(['message' => ['nullable', 'uuid']]);
        $me = $request->user();
        [$model, $member] = $this->access->find($me, $conversation);
        $member = $this->messages->read($me, $model, $member, $data['message'] ?? null);

        return ApiResponse::success(['unread_count' => $member->unread_count, 'unread' => $this->conversations->unread($me)]);
    }

    public function delivered(Request $request, string $conversation): JsonResponse
    {
        $data = $request->validate(['message' => ['required', 'uuid']]);
        $me = $request->user();
        [$model, $member] = $this->access->find($me, $conversation);
        $this->messages->delivered($me, $model, $member, $data['message']);

        return ApiResponse::success(null);
    }

    public function typing(Request $request, string $conversation): JsonResponse
    {
        $me = $request->user();
        [$model] = $this->access->find($me, $conversation);
        $this->realtime->conversation($model, 'typing', ['user' => $me->uuid, 'name' => $me->name], toOthers: true);

        return ApiResponse::success(null);
    }

    public function heartbeat(Request $request): JsonResponse
    {
        $this->presence->touch($request->user());

        return ApiResponse::success(null);
    }

    public function media(Request $request, string $conversation): JsonResponse
    {
        $data = $request->validate(['kind' => ['nullable', Rule::in(['image', 'document', 'audio'])]]);
        [$model] = $this->access->find($request->user(), $conversation);
        $page = $this->messages->media($model, $data['kind'] ?? null)->whereHas('message', fn ($q) => $q->whereNull('deleted_at'))
            ->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (MessageAttachment $a) => $this->payloads->attachment($a) + [
            'message' => $a->message?->uuid,
            'sender_name' => $a->message?->sender?->name,
            'created_at' => $a->created_at?->toIso8601String(),
        ]));
    }
}
