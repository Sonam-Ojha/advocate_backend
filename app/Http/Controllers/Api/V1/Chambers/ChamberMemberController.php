<?php

namespace App\Http\Controllers\Api\V1\Chambers;

use App\Enums\ChamberPermission;
use App\Enums\MembershipRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chambers\ChamberMemberRequest;
use App\Http\Resources\Chambers\ChamberPresenter;
use App\Models\User;
use App\Services\Chambers\ChamberMembership;
use App\Services\Chambers\MemberActivityFeed;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Chamber members (Phase 08): list, change role / permissions, remove
 * (with reassignment) and member activity history.
 */
class ChamberMemberController extends Controller
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly ChamberMembership $membership,
        private readonly ChamberPresenter $presenter,
    ) {}

    /** GET /api/v1/chambers/{chamber}/members */
    public function index(Request $request, string $chamber): JsonResponse
    {
        $context = $this->practice->chamberContext($request->user(), $chamber);
        $ownerId = $context->organization->owner_id;
        $members = $context->organization->activeMembers()->orderBy('users.name')->get()
            ->sortBy(fn (User $user) => [
                $user->id === $ownerId ? 0 : 1,
                (MembershipRole::tryFrom((string) $user->pivot->role) ?? MembershipRole::Staff)->rank(),
                mb_strtolower($user->name),
            ])
            ->values();

        return ApiResponse::success(['items' => $members->map(fn (User $user) => $this->presenter->member($context, $user))->all()]);
    }

    /** PATCH /api/v1/chambers/{chamber}/members/{user} */
    public function update(ChamberMemberRequest $request, string $chamber, string $user): JsonResponse
    {
        $context = $this->practice->chamberContext($request->user(), $chamber);
        $this->practice->authorize($context, ChamberPermission::ManageMembers);
        $member = $this->member($context, $user);
        $this->membership->updateMember($context, $member, $request->validated());

        return ApiResponse::success(['member' => $this->presenter->member($context, $this->member($context, $user))], __('chambers.member_updated'));
    }

    /** DELETE /api/v1/chambers/{chamber}/members/{user} — {reassign_to?} */
    public function destroy(Request $request, string $chamber, string $user): JsonResponse
    {
        $context = $this->practice->chamberContext($request->user(), $chamber);
        $this->practice->authorize($context, ChamberPermission::ManageMembers);
        $member = $this->member($context, $user);
        $request->validate(['reassign_to' => ['sometimes', 'nullable', 'uuid']]);
        $reassignTo = null;
        if ($request->filled('reassign_to')) {
            $reassignTo = $this->practice->activeMember($context, (string) $request->input('reassign_to'))
                ?? throw ValidationException::withMessages(['reassign_to' => [__('chambers.validation.not_a_member')]]);
        }
        $counts = $this->membership->remove($context, $member, $reassignTo);

        return ApiResponse::success(['reassigned' => $counts], __('chambers.member_removed'));
    }

    /** GET /api/v1/chambers/{chamber}/members/{user}/activity?before= */
    public function activity(Request $request, string $chamber, string $user, MemberActivityFeed $feed): JsonResponse
    {
        $context = $this->practice->chamberContext($request->user(), $chamber);
        if ($user !== $context->user->uuid) {
            $this->practice->authorize($context, ChamberPermission::ViewStatistics);
        }
        // Former members keep their history in the chamber; anyone else is 404.
        $member = $context->organization->members()->where('users.uuid', $user)->firstOrFail();

        return ApiResponse::success($feed->for($context->organization, $member, $request->query('before')));
    }

    private function member(PracticeContext $context, string $uuid): User
    {
        return $context->organization->activeMembers()->where('users.uuid', $uuid)->firstOrFail();
    }
}
