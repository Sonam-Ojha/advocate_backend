<?php

namespace App\Http\Controllers\Api\V1\ClientPortal;

use App\Http\Controllers\Controller;
use App\Services\Practice\ClientInvitations;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Invitation links opened by clients. The lookup is public (the person may
 * not have an account yet) but reveals only what the invitee needs: who
 * invited them, a masked contact hint and the link's state.
 */
class InvitationController extends Controller
{
    public function __construct(private readonly ClientInvitations $invitations) {}

    /** GET /api/v1/invitations/{token} */
    public function show(string $token): JsonResponse
    {
        $invitation = $this->invitations->find($token);
        if ($invitation === null) {
            return ApiResponse::error(__('practice.invitation_invalid'), 'invitation_invalid', 404);
        }

        return ApiResponse::success([
            'status' => $invitation->status(),
            'client_name' => $invitation->client?->name,
            'advocate_name' => $invitation->inviter?->name,
            'practice_name' => $invitation->organization?->name,
            'phone_hint' => $this->maskPhone($invitation->phone),
            'email_hint' => $this->maskEmail($invitation->email),
            'expires_at' => $invitation->expires_at?->toIso8601String(),
        ]);
    }

    /** POST /api/v1/invitations/{token}/accept (signed-in client) */
    public function accept(Request $request, string $token): JsonResponse
    {
        $client = $this->invitations->accept($request->user(), $token);

        return ApiResponse::success([
            'client_name' => $client->name,
            'cases_count' => $client->cases()->whereNull('cases.archived_at')->count(),
        ], __('practice.invitation_accepted'));
    }

    private function maskPhone(?string $phone): ?string
    {
        return $phone === null ? null : str_repeat('•', max(0, strlen($phone) - 4)).substr($phone, -4);
    }

    private function maskEmail(?string $email): ?string
    {
        if ($email === null || ! str_contains($email, '@')) {
            return null;
        }
        [$local, $domain] = explode('@', $email, 2);

        return mb_substr($local, 0, 1).'•••@'.$domain;
    }
}
