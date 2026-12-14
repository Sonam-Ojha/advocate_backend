<?php

namespace App\Http\Controllers\Api\V1\Chambers;

use App\Enums\ChamberInvitationStatus;
use App\Enums\ChamberPermission;
use App\Enums\MembershipRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chambers\ChamberInvitationRequest;
use App\Http\Resources\Chambers\ChamberPresenter;
use App\Models\ChamberInvitation;
use App\Services\Chambers\ChamberInvitations;
use App\Services\Practice\PracticeAccess;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Chamber-side invitations (Phase 08): list, invite, cancel. */
class ChamberInvitationController extends Controller
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly ChamberInvitations $invitations,
        private readonly ChamberPresenter $presenter,
    ) {}

    /** GET /api/v1/chambers/{chamber}/invitations?status=pending|all */
    public function index(Request $request, string $chamber): JsonResponse
    {
        $context = $this->practice->chamberContext($request->user(), $chamber);
        $this->practice->authorize($context, ChamberPermission::InviteMembers);
        $this->invitations->expireDue($context->organization);

        $items = $context->organization->chamberInvitations()
            ->with(['organization', 'inviter'])
            ->when($request->query('status', 'pending') !== 'all', fn ($q) => $q->where('status', ChamberInvitationStatus::Pending->value))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(200)
            ->get();

        return ApiResponse::success(['items' => $items->map(fn (ChamberInvitation $i) => $this->presenter->invitation($i))->all()]);
    }

    /** POST /api/v1/chambers/{chamber}/invitations */
    public function store(ChamberInvitationRequest $request, string $chamber): JsonResponse
    {
        $context = $this->practice->chamberContext($request->user(), $chamber);
        $this->practice->authorize($context, ChamberPermission::InviteMembers);
        $data = $request->validated();
        $invitation = $this->invitations->invite($context, $data['contact'], MembershipRole::from($data['role']), $data['message'] ?? null);

        return ApiResponse::success(['invitation' => $this->presenter->invitation($invitation->load(['organization', 'inviter']))], __('chambers.invitation_sent'), 201);
    }

    /** DELETE /api/v1/chambers/{chamber}/invitations/{invitation} */
    public function destroy(Request $request, string $chamber, string $invitation): JsonResponse
    {
        $context = $this->practice->chamberContext($request->user(), $chamber);
        $this->practice->authorize($context, ChamberPermission::InviteMembers);
        $record = $context->organization->chamberInvitations()->where('uuid', $invitation)->firstOrFail();
        $this->invitations->cancel($context, $record);

        return ApiResponse::success(['invitation' => $this->presenter->invitation($record->load(['organization', 'inviter']))], __('chambers.invitation_cancelled'));
    }
}
