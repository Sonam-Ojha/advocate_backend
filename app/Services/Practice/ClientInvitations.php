<?php

namespace App\Services\Practice;

use App\Models\Client;
use App\Models\ClientInvitation;
use App\Models\User;
use App\Notifications\Practice\ClientInvitationMail;
use App\Notifications\Practice\ClientJoinedNotification;
use App\Services\Reminders\HearingReminders;
use App\Support\Api\ApiAbort;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Client portal invitations.
 *
 * The advocate invites a client record; the API returns a one-time link
 * (`{FRONTEND_APP_URL}/invite/{token}`) that the advocate can share, and
 * emails it when the client has an email address and mail is enabled. SMS
 * delivery waits for the SMS provider (KNOWN_ISSUES): sms_status records
 * "pending_provider". Only the token's SHA-256 hash is stored.
 *
 * Accepting links the signed-in client account to the client record. The
 * account must match the invitation's contact: the same verified mobile
 * number, or the same **verified** email address (KNOWN_ISSUES #196: a typed
 * email proves nothing; an unverified match is refused with
 * `invitation_email_unverified` until the account verifies the address).
 *
 * Phase 18 (D6, KNOWN_ISSUES #186): a person without an account may register
 * as a client with an open invitation even while client self-registration is
 * closed. `forRegistration()` checks the link and the contact before the
 * account exists; when the registration OTP proved the invited number,
 * `claim()` links it inside the registration transaction with the invitation
 * and client rows locked, so a link is used once and a failed claim leaves no
 * account behind. An email match is not linked at registration: the new
 * client verifies the address, then accepts (`accept()`).
 */
class ClientInvitations
{
    public function __construct(private readonly AdvocateStatistics $statistics) {}

    /**
     * @return array{invitation: ClientInvitation, link: string}
     */
    public function invite(PracticeContext $context, Client $client): array
    {
        if ($client->isArchived()) {
            ApiAbort::with(__('practice.client_archived'), 'client_archived', 409);
        }
        if ($client->user_id !== null) {
            ApiAbort::with(__('practice.client_already_linked'), 'client_already_linked', 409);
        }
        if ($client->phone === null && $client->email === null) {
            ApiAbort::with(__('practice.client_contact_required'), 'client_contact_required', 422);
        }

        $token = Str::random(48);

        $invitation = DB::transaction(function () use ($context, $client, $token) {
            $this->revokeOpen($client);

            return ClientInvitation::create([
                'organization_id' => $client->organization_id,
                'client_id' => $client->id,
                'invited_by' => $context->user->id,
                'token_hash' => ClientInvitation::hashToken($token),
                'phone' => $client->phone,
                'email' => $client->email,
                'email_status' => 'not_sent',
                'sms_status' => $client->phone !== null ? 'pending_provider' : 'not_sent',
                'expires_at' => now()->addDays(max(1, (int) config('legalworkspace.practice.invitation_ttl_days'))),
            ]);
        });

        $link = $this->link($token);

        if ($client->email !== null && config('legalworkspace.notifications.channels.mail.enabled')) {
            try {
                Notification::route('mail', $client->email)->notify(
                    (new ClientInvitationMail($client->name, $context->organization->name, $context->user->name, $link, $invitation->expires_at))
                        ->locale($client->preferred_locale ?: config('app.locale'))
                );
                $invitation->forceFill(['email_status' => 'sent'])->save();
            } catch (Throwable $e) {
                report($e);
                $invitation->forceFill(['email_status' => 'failed'])->save();
            }
        }

        $this->statistics->refresh($context->user->id);

        return ['invitation' => $invitation->refresh(), 'link' => $link];
    }

    public function revokeOpen(Client $client): int
    {
        return $client->invitations()
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }

    /** The invitation for a link token, or null (unknown token). */
    public function find(string $token): ?ClientInvitation
    {
        if (strlen($token) < 20 || strlen($token) > 128) {
            return null;
        }

        return ClientInvitation::query()
            ->with(['client', 'organization', 'inviter'])
            ->where('token_hash', ClientInvitation::hashToken($token))
            ->first();
    }

    public function accept(User $user, string $token): Client
    {
        $invitation = $this->find($token);
        if ($invitation === null) {
            ApiAbort::with(__('practice.invitation_invalid'), 'invitation_invalid', 404);
        }
        $this->ensureClaimable($invitation, $user);
        $phone = $this->phoneMatches($invitation, $user->phone_verified_at !== null ? $user->phone : null);
        if (! $phone && $this->emailMatches($invitation, $user->email) && $user->email_verified_at === null) {
            ApiAbort::with(__('practice.invitation_email_unverified'), 'invitation_email_unverified', 403);
        }
        if (! $phone && ! ($this->emailMatches($invitation, $user->email) && $user->email_verified_at !== null)) {
            ApiAbort::with(__('practice.invitation_mismatch'), 'invitation_mismatch', 403);
        }

        $client = DB::transaction(fn () => $this->linkAccount($user, $invitation));
        $this->afterAccept($invitation, $client);

        return $client;
    }

    /**
     * Phase 18: the open invitation a new client account registers with. Checks only (nothing is written): the link exists, is
     * open, its client record is active and not linked, and the contact being registered is the one the invitation was sent to
     * (the same email, or the same mobile number; the registration proves the number with an OTP). Whether it may be linked at once
     * is `provenAtRegistration()`.
     */
    public function forRegistration(string $token, ?string $email, ?string $phone): ClientInvitation
    {
        $invitation = $this->find($token);
        if ($invitation === null) {
            ApiAbort::with(__('practice.invitation_invalid'), 'invitation_invalid', 404);
        }
        $this->ensureClaimable($invitation);
        if (! $this->phoneMatches($invitation, $phone) && ! $this->emailMatches($invitation, $email)) {
            ApiAbort::with(__('practice.invitation_register_mismatch'), 'invitation_mismatch', 403);
        }

        return $invitation;
    }

    /**
     * Whether the registration itself proved the invited contact: only the mobile number (OTP). An email typed in the form is not
     * proof (#196): that invitation is accepted after the new account verifies the address.
     */
    public function provenAtRegistration(ClientInvitation $invitation, ?string $otpVerifiedPhone): bool
    {
        return $this->phoneMatches($invitation, $otpVerifiedPhone);
    }

    /**
     * Open invitations sent to this mobile number whose client record is active and not linked yet, newest first.
     *
     * Owner decision 2026-12-23 ("ikdam easy"): an invited client simply signs in with that number and the OTP, with no
     * link to paste. The OTP proves the number, as it does when a client registers with the link (provenAtRegistration).
     *
     * @return Collection<int, ClientInvitation>
     */
    public function openForPhone(?string $phone): Collection
    {
        if ($phone === null || $phone === '') {
            return new Collection;
        }

        return ClientInvitation::query()
            ->with(['client', 'organization', 'inviter'])
            ->where('phone', $phone)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->whereHas('client', fn ($query) => $query->whereNull('user_id')->whereNull('archived_at'))
            ->latest('id')
            ->get();
    }

    /**
     * Must run inside a transaction: links an account whose number the OTP just proved to each of these invitations
     * (each re-checked with its rows locked). Run afterAccept() for every pair after the commit.
     *
     * @param  iterable<ClientInvitation>  $invitations
     * @return list<array{0: ClientInvitation, 1: Client}>
     */
    public function claimAll(User $user, iterable $invitations): array
    {
        $linked = [];
        foreach ($invitations as $invitation) {
            $linked[] = [$invitation, $this->linkAccount($user, $invitation)];
        }

        return $linked;
    }

    /** Inside the registration transaction: links the new account (checks again with the rows locked). */
    public function claim(User $user, ClientInvitation $invitation): Client
    {
        return $this->linkAccount($user, $invitation);
    }

    /** After the commit: statistics, the advocate's notice and hearing reminders for the client. */
    public function afterAccept(ClientInvitation $invitation, Client $client): void
    {
        $this->statistics->refresh($invitation->invited_by);
        if ($client->advocate_id !== $invitation->invited_by) {
            $this->statistics->refresh($client->advocate_id);
        }

        $invitation->inviter?->notify(new ClientJoinedNotification($client->name));
        // The client now gets hearing reminders for their cases (Phase 07).
        app(HearingReminders::class)->planClient($client);
    }

    /** Must run inside a transaction: locks the invitation and the client, re-checks both, then links them (single use). */
    private function linkAccount(User $user, ClientInvitation $invitation): Client
    {
        $locked = ClientInvitation::query()->whereKey($invitation->id)->lockForUpdate()->firstOrFail();
        $this->ensureClaimable($locked, $user);
        $client = Client::query()->whereKey($locked->client_id)->lockForUpdate()->firstOrFail();
        $client->forceFill(['user_id' => $user->id])->save();
        $locked->forceFill(['accepted_at' => now(), 'accepted_by' => $user->id])->save();
        $invitation->setRawAttributes($locked->getAttributes(), true);

        return $client;
    }

    /** The link is open and its client record active and not linked to another account ($user = the account accepting). */
    private function ensureClaimable(ClientInvitation $invitation, ?User $user = null): void
    {
        if (! $invitation->isOpen()) {
            $status = $invitation->status();
            // "accepted" = already used: its own message (the success text of the accept endpoint is not an error message).
            ApiAbort::with(__($status === 'accepted' ? 'practice.invitation_used' : 'practice.invitation_'.$status), 'invitation_'.$status, 410);
        }
        $client = Client::query()->find($invitation->client_id);
        if ($client === null || $client->isArchived()) {
            ApiAbort::with(__('practice.invitation_revoked'), 'invitation_revoked', 410);
        }
        if ($client->user_id !== null && ($user === null || $client->user_id !== $user->id)) {
            ApiAbort::with(__('practice.client_already_linked'), 'client_already_linked', 409);
        }
    }

    public function link(string $token): string
    {
        return config('legalworkspace.frontend.app_url').'/invite/'.$token;
    }

    /** $phone must already be verified (an OTP-verified account number, or the number the registration OTP proves). */
    private function phoneMatches(ClientInvitation $invitation, ?string $phone): bool
    {
        return $invitation->phone !== null && $phone !== null && hash_equals($invitation->phone, $phone);
    }

    /** The same address only; whether it is verified is the caller's check. */
    private function emailMatches(ClientInvitation $invitation, ?string $email): bool
    {
        return $invitation->email !== null && $email !== null
            && hash_equals(Str::lower(trim($invitation->email)), Str::lower(trim($email)));
    }
}
