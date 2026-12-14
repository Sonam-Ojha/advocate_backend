<?php

namespace App\Http\Controllers\Api\V1\Chambers;

use App\Http\Controllers\Controller;
use App\Http\Resources\Chambers\ChamberPresenter;
use App\Models\ChamberInvitation;
use App\Services\Chambers\ChamberInvitations;
use App\Services\Practice\PracticeAccess;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Invitee side (Phase 08): the signed-in advocate's chamber invitations. */
class MyChamberInvitationController extends Controller
{
    public function __construct(
        private readonly ChamberInvitations $invitations,
        private readonly ChamberPresenter $presenter,
        private readonly PracticeAccess $practice,
    ) {}

    /** GET /api/v1/chamber-invitations */
    public function index(Request $request): JsonResponse
    {
        $items = $this->invitations->forUser($request->user())
            ->with(['organization', 'inviter'])
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        // Phase 09: invitations sent to an email appear only after the user verifies it;
        // the hint never says whether such an invitation exists.
        $user = $request->user();

        return ApiResponse::success([
            'items' => $items->map(fn (ChamberInvitation $i) => $this->presenter->invitation($i, true))->all(),
            'email_verification_needed' => $user->email !== null && $user->email_verified_at === null,
        ]);
    }

    /** POST /api/v1/chamber-invitations/{invitation}/accept */
    public function accept(Request $request, string $invitation): JsonResponse
    {
        $user = $request->user();
        $organization = $this->invitations->accept($user, $this->invitations->findForUser($user, $invitation));
        $context = $this->practice->chamberContext($user, $organization->uuid);

        return ApiResponse::success(['practice' => $this->presenter->practice($context, $this->practice->defaultPractice($user)?->uuid)], __('chambers.invitation_accepted'));
    }

    /** POST /api/v1/chamber-invitations/{invitation}/reject */
    public function reject(Request $request, string $invitation): JsonResponse
    {
        $user = $request->user();
        $record = $this->invitations->reject($user, $this->invitations->findForUser($user, $invitation));

        return ApiResponse::success(['invitation' => $this->presenter->invitation($record->load(['organization', 'inviter']), true)], __('chambers.invitation_rejected'));
    }
}
