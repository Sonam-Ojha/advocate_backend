<?php

namespace App\Http\Controllers\Api\V1\Chat;

use App\Enums\ConversationRequestStatus;
use App\Enums\ConversationRequestType;
use App\Enums\ConversationRole;
use App\Enums\GroupPosting;
use App\Enums\GroupVisibility;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\ConversationMember;
use App\Models\ConversationRequest;
use App\Rules\DocumentFile;
use App\Services\Messaging\ChatPayloads;
use App\Services\Messaging\ConversationAccess;
use App\Services\Messaging\Groups;
use App\Services\Messaging\MessageFiles;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Groups (Phase 14): create, edit, photo, discover and join public groups, invitations and join
 * requests, roles, removal, leaving and ownership transfer. Advocates only.
 */
class GroupController extends Controller
{
    public function __construct(
        private readonly Groups $groups,
        private readonly ConversationAccess $access,
        private readonly ChatPayloads $payloads,
        private readonly MessageFiles $files,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:80'],
            'description' => ['nullable', 'string', 'max:1000'],
            'visibility' => ['required', Rule::in(GroupVisibility::values())],
            'join_approval' => ['nullable', 'boolean'],
            'posting' => ['nullable', Rule::in(GroupPosting::values())],
            'chamber' => ['nullable', 'uuid'],
            'members' => ['nullable', 'array', 'max:50'],
            'members.*' => ['uuid'],
        ]);
        $me = $request->user();
        $member = $this->groups->create($me, $data);

        return ApiResponse::success($this->payloads->conversation($member->load('conversation'), $me), status: 201);
    }

    public function update(Request $request, string $group): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:3', 'max:80'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'visibility' => ['sometimes', Rule::in(GroupVisibility::values())],
            'join_approval' => ['sometimes', 'boolean'],
            'posting' => ['sometimes', Rule::in(GroupPosting::values())],
        ]);
        $me = $request->user();
        [$model, $member] = $this->groupOf($request, $group);
        $this->groups->update($me, $model, $member, $data);

        return ApiResponse::success($this->payloads->conversation($member->refresh()->load('conversation'), $me));
    }

    public function storePhoto(Request $request, string $group): JsonResponse
    {
        $request->validate(['photo' => ['required', new DocumentFile(imagesOnly: true)]]);
        [$model, $member] = $this->groupOf($request, $group);
        $this->groups->setPhoto($model, $member, $request->file('photo'));

        return ApiResponse::success($this->payloads->groupSummary($model->refresh(), $member));
    }

    public function destroyPhoto(Request $request, string $group): JsonResponse
    {
        [$model, $member] = $this->groupOf($request, $group);
        $this->groups->removePhoto($model, $member);

        return ApiResponse::success($this->payloads->groupSummary($model->refresh(), $member));
    }

    /** The group photo: members, invited people, and anyone for a public group. */
    public function photo(Request $request, string $group): StreamedResponse
    {
        $model = $this->groups->visibleGroup($request->user(), $group);
        if ($model->photo_path === null) {
            throw (new ModelNotFoundException)->setModel(Conversation::class);
        }

        return $this->files->response($model->photo_disk, $model->photo_path, (string) $model->photo_mime, 'group.'.pathinfo($model->photo_path, PATHINFO_EXTENSION), true);
    }

    public function discover(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $me = $request->user();
        $page = $this->groups->discover($me, $data['q'] ?? null)->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (Conversation $group) => $this->publicGroup($group, $me)));
    }

    public function show(Request $request, string $group): JsonResponse
    {
        $me = $request->user();

        return ApiResponse::success($this->publicGroup($this->groups->visibleGroup($me, $group), $me));
    }

    public function join(Request $request, string $group): JsonResponse
    {
        $data = $request->validate(['message' => ['nullable', 'string', 'max:300']]);
        $me = $request->user();
        $result = $this->groups->join($me, $this->groups->visibleGroup($me, $group), $data['message'] ?? null);

        return ApiResponse::success(['status' => $result]);
    }

    public function requests(Request $request, string $group): JsonResponse
    {
        [$model, $member] = $this->groupOf($request, $group);
        $this->groups->ensureAdmin($model, $member);
        $rows = ConversationRequest::query()->where('conversation_id', $model->id)->where('status', ConversationRequestStatus::Pending->value)
            ->with('user.roles')->orderBy('id')->get();

        return ApiResponse::success(['items' => $rows->map(fn (ConversationRequest $r) => [
            'uuid' => $r->uuid, 'type' => $r->type->value, 'message' => $r->message,
            'user' => $this->payloads->person($r->user), 'created_at' => $r->created_at?->toIso8601String(),
        ])->values()]);
    }

    public function decide(Request $request, string $group, string $pending): JsonResponse
    {
        $data = $request->validate(['approve' => ['required', 'boolean']]);
        [$model, $member] = $this->groupOf($request, $group);
        $row = ConversationRequest::query()->where('uuid', $pending)->firstOrFail();
        $this->groups->decide($request->user(), $model, $member, $row, (bool) $data['approve']);

        return ApiResponse::success(null);
    }

    public function invite(Request $request, string $group): JsonResponse
    {
        $data = $request->validate(['users' => ['required', 'array', 'min:1', 'max:50'], 'users.*' => ['uuid']]);
        [$model, $member] = $this->groupOf($request, $group);

        return ApiResponse::success(['count' => $this->groups->invite($request->user(), $model, $member, $data['users'])]);
    }

    public function invitations(Request $request): JsonResponse
    {
        $me = $request->user();
        $rows = ConversationRequest::query()->where('user_id', $me->id)->where('type', ConversationRequestType::Invite->value)
            ->where('status', ConversationRequestStatus::Pending->value)->with(['conversation', 'requester.roles'])->orderByDesc('id')->get();

        return ApiResponse::success(['items' => $rows->map(fn (ConversationRequest $r) => [
            'uuid' => $r->uuid,
            'group' => $this->publicGroup($r->conversation, $me),
            'invited_by' => $r->requester !== null ? $this->payloads->person($r->requester) : null,
            'created_at' => $r->created_at?->toIso8601String(),
        ])->values()]);
    }

    public function answer(Request $request, string $invitation): JsonResponse
    {
        $data = $request->validate(['accept' => ['required', 'boolean']]);
        $row = ConversationRequest::query()->where('uuid', $invitation)->firstOrFail();
        $this->groups->answerInvitation($request->user(), $row, (bool) $data['accept']);

        return ApiResponse::success(['conversation' => $data['accept'] ? $row->conversation->uuid : null]);
    }

    public function setRole(Request $request, string $group, string $user): JsonResponse
    {
        $data = $request->validate(['role' => ['required', Rule::in([ConversationRole::Admin->value, ConversationRole::Member->value])]]);
        [$model, $member] = $this->groupOf($request, $group);
        $this->groups->setRole($request->user(), $model, $member, $this->target($model, $user), ConversationRole::from($data['role']));

        return ApiResponse::success(null);
    }

    public function removeMember(Request $request, string $group, string $user): JsonResponse
    {
        [$model, $member] = $this->groupOf($request, $group);
        $this->groups->remove($request->user(), $model, $member, $this->target($model, $user));

        return ApiResponse::success(null);
    }

    public function leave(Request $request, string $group): JsonResponse
    {
        [$model, $member] = $this->groupOf($request, $group);
        $this->groups->leave($request->user(), $model, $member);

        return ApiResponse::success(null);
    }

    public function transfer(Request $request, string $group): JsonResponse
    {
        $data = $request->validate(['user' => ['required', 'uuid']]);
        [$model, $member] = $this->groupOf($request, $group);
        $this->groups->transfer($request->user(), $model, $member, $this->target($model, $data['user']));

        return ApiResponse::success(null);
    }

    /** @return array{0: Conversation, 1: ConversationMember} */
    private function groupOf(Request $request, string $uuid): array
    {
        [$model, $member] = $this->access->find($request->user(), $uuid);
        if (! $model->isGroup()) {
            throw (new ModelNotFoundException)->setModel(Conversation::class);
        }

        return [$model, $member];
    }

    private function target(Conversation $group, string $userUuid): ConversationMember
    {
        return $group->activeMembers()->whereHas('user', fn ($q) => $q->where('uuid', $userUuid))->with('user')->firstOrFail();
    }

    /** @return array<string, mixed> what anyone who can see the group may know (no messages) */
    private function publicGroup(Conversation $group, $me): array
    {
        $member = $group->members()->where('user_id', $me->id)->first();
        $pending = ConversationRequest::query()->where('conversation_id', $group->id)->where('user_id', $me->id)
            ->where('status', ConversationRequestStatus::Pending->value)->first();

        return [
            'uuid' => $group->uuid,
            'name' => $group->name,
            'initials' => $this->payloads->initials((string) $group->name),
            'created_at' => $group->created_at?->toIso8601String(),
            ...$this->payloads->groupSummary($group, $member),
            'my_status' => $member !== null && $member->left_at === null ? 'member' : ($pending?->type === ConversationRequestType::Invite ? 'invited' : ($pending !== null ? 'requested' : 'none')),
        ];
    }
}
