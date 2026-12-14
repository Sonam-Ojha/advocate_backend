<?php

namespace App\Http\Resources\Practice;

use App\Models\Client;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A client as the practice sees it (advocates only).
 *
 * @mixin Client
 */
class ClientResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Client $client */
        $client = $this->resource;
        $invitation = $client->relationLoaded('latestInvitation') ? $client->latestInvitation : null;

        return [
            'uuid' => $client->uuid,
            'type' => $client->type?->value,
            'name' => $client->name,
            'phone' => $client->phone,
            'alternate_phone' => $client->alternate_phone,
            'email' => $client->email,
            'address' => $client->address,
            'city' => $client->city,
            'state' => $client->state,
            'pincode' => $client->pincode,
            'preferred_locale' => $client->preferred_locale,
            'internal_notes' => $client->internal_notes,
            'archived' => $client->isArchived(),
            'archived_at' => $client->archived_at?->toIso8601String(),
            'advocate' => $client->relationLoaded('advocate') && $client->advocate
                ? ['uuid' => $client->advocate->uuid, 'name' => $client->advocate->name]
                : null,
            'portal' => [
                'status' => $client->relationLoaded('latestInvitation') ? $client->portalStatus()->value : ($client->user_id ? 'linked' : 'none'),
                'invitation' => $invitation ? InvitationResource::make($invitation)->resolve($request) : null,
            ],
            'cases_count' => $this->when(array_key_exists('cases_count', $client->getAttributes()), fn () => (int) $client->getAttributes()['cases_count']),
            'created_at' => $client->created_at?->toIso8601String(),
            'updated_at' => $client->updated_at?->toIso8601String(),
        ];
    }
}
