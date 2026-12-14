<?php

namespace App\Http\Controllers\Api\V1\Practice;

use App\Enums\ChamberPermission;
use App\Http\Controllers\Controller;
use App\Http\Resources\Practice\InvitationResource;
use App\Services\Practice\AdvocateStatistics;
use App\Services\Practice\ClientInvitations;
use App\Services\Practice\PracticeAccess;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Client portal invitations, sent by the advocate. */
class ClientInvitationController extends Controller
{
    public function __construct(
        private readonly PracticeAccess $access,
        private readonly ClientInvitations $invitations,
    ) {}

    /**
     * POST /api/v1/clients/{client}/invitation — creates a new link (any
     * earlier open link stops working). The link is returned once so the
     * advocate can share it; it is emailed when the client has an email.
     */
    public function store(Request $request, string $client): JsonResponse
    {
        $context = $this->access->contextWith($request->user(), ChamberPermission::ManageCases);
        $record = $this->access->findClient($context, $client);

        ['invitation' => $invitation, 'link' => $link] = $this->invitations->invite($context, $record);

        return ApiResponse::success([
            'invitation' => InvitationResource::make($invitation)->resolve($request),
            'link' => $link,
        ], __('practice.invitation_created'), 201);
    }

    /** DELETE /api/v1/clients/{client}/invitation — revokes the open link. */
    public function destroy(Request $request, string $client, AdvocateStatistics $statistics): JsonResponse
    {
        $context = $this->access->contextWith($request->user(), ChamberPermission::ManageCases);
        $record = $this->access->findClient($context, $client);
        $this->invitations->revokeOpen($record);
        $statistics->refresh($context->user->id);

        return ApiResponse::success(null, __('practice.invitation_revoked_done'));
    }
}
