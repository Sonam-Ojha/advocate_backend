<?php

namespace App\Http\Resources\Practice;

use App\Models\ClientInvitation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Invitation history entry (advocates only; never includes the token).
 *
 * @mixin ClientInvitation
 */
class InvitationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ClientInvitation $invitation */
        $invitation = $this->resource;

        return [
            'uuid' => $invitation->uuid,
            'status' => $invitation->status(),
            'phone' => $invitation->phone,
            'email' => $invitation->email,
            'email_status' => $invitation->email_status,
            'sms_status' => $invitation->sms_status,
            'sent_at' => $invitation->created_at?->toIso8601String(),
            'expires_at' => $invitation->expires_at?->toIso8601String(),
            'accepted_at' => $invitation->accepted_at?->toIso8601String(),
            'revoked_at' => $invitation->revoked_at?->toIso8601String(),
        ];
    }
}
