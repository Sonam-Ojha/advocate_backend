<?php

namespace App\Services\Network;

use App\Enums\ReferralStatus;
use App\Models\AdvocateConnection;
use App\Models\CaseReferral;
use App\Models\CaseReferralFile;
use App\Models\User;

/** API shapes of connections and referrals (Phase 13): what each side may see, decided here. */
class NetworkPayloads
{
    public function __construct(
        private readonly NetworkProfiles $profiles,
        private readonly Referrals $referrals,
    ) {}

    public function connection(AdvocateConnection $row, User $viewer): array
    {
        $other = $row->requester_id === $viewer->id ? $row->addressee : $row->requester;

        return [
            'uuid' => $row->uuid,
            'status' => $row->status->value,
            'direction' => $row->requester_id === $viewer->id ? 'sent' : 'received',
            'message' => $row->message,
            'requested_at' => $row->requested_at?->toIso8601String(),
            'responded_at' => $row->responded_at?->toIso8601String(),
            'advocate' => $this->profiles->card($other, $viewer),
        ];
    }

    public function referral(CaseReferral $referral, User $viewer, bool $detail = false): array
    {
        $sent = $referral->from_user_id === $viewer->id;
        $open = $this->referrals->canOpenFiles($referral, $viewer);
        $files = $referral->relationLoaded('files') ? $referral->files->whereNull('removed_at')->values() : $referral->files()->whereNull('removed_at')->get();

        $payload = [
            'uuid' => $referral->uuid,
            'reference' => $referral->reference,
            'direction' => $sent ? 'sent' : 'received',
            'status' => $referral->status->value,
            'title' => $referral->title,
            'case_reference' => $referral->case_reference,
            'court' => $referral->court,
            'case_type' => $referral->case_type->value,
            'from' => $this->profiles->card($referral->sender, $viewer),
            'to' => $this->profiles->card($referral->recipient, $viewer),
            'files_count' => $files->count(),
            'created_at' => $referral->created_at?->toIso8601String(),
            'responded_at' => $referral->responded_at?->toIso8601String(),
            'closed_at' => $referral->closed_at?->toIso8601String(),
        ];
        if (! $detail) {
            return $payload;
        }

        return [
            ...$payload,
            'description' => $referral->description,
            'consent' => [
                'confirmed' => $referral->consent_confirmed,
                'confirmed_at' => $referral->consent_confirmed_at?->toIso8601String(),
                'note' => $referral->consent_note,
            ],
            'response_note' => $referral->response_note,
            // File names and downloads only for someone who may open them; otherwise just the count above.
            'files' => $open ? $files->map(fn (CaseReferralFile $file) => $this->file($file))->all() : null,
            // The sender's own link to their case; the recipient never receives it.
            'linked_case' => $sent && $referral->legalCase ? ['uuid' => $referral->legalCase->uuid, 'title' => $referral->legalCase->title] : null,
            'can' => [
                'respond' => ! $sent && $referral->status === ReferralStatus::Pending,
                'withdraw' => $sent && $referral->status->isOpen(),
                'complete' => $referral->status === ReferralStatus::Accepted,
                'manage_files' => $sent && $referral->status->isOpen(),
                'open_files' => $open,
            ],
            'events' => $referral->events()->with('actor')->orderBy('id')->get()->map(fn ($event) => [
                'type' => $event->type->value,
                'actor' => $event->actor?->name,
                'by_me' => $event->actor_id === $viewer->id,
                'at' => $event->created_at?->toIso8601String(),
            ])->all(),
        ];
    }

    public function file(CaseReferralFile $file): array
    {
        return [
            'uuid' => $file->uuid,
            'title' => $file->title,
            'extension' => $file->extension,
            'mime_type' => $file->mime_type,
            'size_bytes' => $file->size_bytes,
            'from_case' => $file->source_document_id !== null,
            'added_at' => $file->created_at?->toIso8601String(),
        ];
    }
}
