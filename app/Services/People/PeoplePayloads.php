<?php

namespace App\Services\People;

use App\Enums\ReportStatus;
use App\Enums\RestrictionKind;
use App\Models\AccountAdminNote;
use App\Models\AccountDeletionRequest;
use App\Models\AdminAuditLog;
use App\Models\AdvocateVerificationDocument;
use App\Models\AdvocateVerificationRequest;
use App\Models\AuthEvent;
use App\Models\User;
use App\Models\UserRestriction;
use Illuminate\Support\Facades\DB;

/**
 * Payloads of the people module (Phase 16, group A). Account-level data and counts only (D7): sign-in history is limited to
 * time, method, channel, portal, result and reason (no IP address, device or identifier hash); reports about a person are
 * counted by reason, never their snapshots; verification payloads always say `method: "manual"`.
 */
class PeoplePayloads
{
    /** @return array<string, mixed> */
    public function account(User $user): array
    {
        return [
            'uuid' => $user->uuid,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'status' => $user->status?->value,
            'email_verified' => $user->email_verified_at !== null,
            'phone_verified' => $user->phone_verified_at !== null,
            'preferred_locale' => $user->preferred_locale,
            'last_login_at' => $user->last_login_at?->toIso8601String(),
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function advocateRow(User $user, ?string $access): array
    {
        $profile = $user->advocateProfile;
        $stats = $user->advocateStatistic;

        return [
            ...$this->account($user),
            'enrollment_number' => $profile?->enrollment_number,
            'bar_council' => $profile?->bar_council,
            'verification_status' => $profile?->verification_status?->value ?? 'unverified',
            'access_status' => $access,
            'cases' => $stats?->cases_total,
            'clients' => $stats?->clients_total,
            'has_admin_access' => (bool) ($user->has_admin_access ?? false),
        ];
    }

    /** @return array<string, mixed> */
    public function clientRow(User $user): array
    {
        return [
            ...$this->account($user),
            'linked_advocates' => (int) ($user->linked_advocates ?? 0),
            'open_reports' => (int) ($user->open_reports ?? 0),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function signInEvents(User $user): array
    {
        return AuthEvent::query()->where('user_id', $user->id)
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->limit(max(1, (int) config('legalworkspace.people.sign_in_events', 20)))->get()
            ->map(fn (AuthEvent $e) => [
                'uuid' => $e->uuid,
                'type' => $e->type?->value,
                'method' => $e->method?->value,
                'channel' => $e->channel?->value,
                'portal' => $e->portal,
                'reason' => $e->reason,
                'occurred_at' => $e->occurred_at?->toIso8601String(),
            ])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    public function notes(User $user): array
    {
        return AccountAdminNote::query()->with('author')->where('user_id', $user->id)->orderByDesc('id')->limit(100)->get()
            ->map(fn (AccountAdminNote $n) => $this->note($n))->values()->all();
    }

    /** @return array<string, mixed> */
    public function note(AccountAdminNote $note): array
    {
        return [
            'uuid' => $note->uuid,
            'body' => $note->body,
            'author' => $note->author === null ? null : ['uuid' => $note->author->uuid, 'name' => $note->author->name],
            'created_at' => $note->created_at?->toIso8601String(),
        ];
    }

    /**
     * Admin audit entries about the account and its verification / deletion requests.
     *
     * @return list<array<string, mixed>>
     */
    public function auditEntries(User $user): array
    {
        $uuids = [
            (string) $user->uuid,
            ...AdvocateVerificationRequest::query()->where('user_id', $user->id)->pluck('uuid')->map(fn ($u) => (string) $u)->all(),
            ...AccountDeletionRequest::query()->where('user_id', $user->id)->pluck('uuid')->map(fn ($u) => (string) $u)->all(),
        ];

        return AdminAuditLog::query()->with('admin')->whereIn('target_uuid', $uuids)->orderByDesc('id')->limit(50)->get()
            ->map(fn (AdminAuditLog $e) => [
                'uuid' => $e->uuid,
                'action' => $e->action,
                'module' => $e->module,
                'target_type' => $e->target_type,
                'admin' => $e->admin === null ? null : ['uuid' => $e->admin->uuid, 'name' => $e->admin->name],
                'reason' => $e->reason,
                'changes' => $e->changes,
                'result' => $e->result,
                'created_at' => $e->created_at?->toIso8601String(),
            ])->values()->all();
    }

    /**
     * Moderation figures about a person: open reports (counts by reason) and restrictions (kind, dates, whether active).
     *
     * @return array<string, mixed>
     */
    public function moderation(User $user): array
    {
        $byReason = DB::table('content_reports')->where('subject_user_id', $user->id)->where('status', ReportStatus::Open->value)
            ->selectRaw('reason, COUNT(*) as total')->groupBy('reason')->pluck('total', 'reason')->map(fn ($n) => (int) $n)->all();
        $restrictions = UserRestriction::query()->where('user_id', $user->id)->orderByDesc('id')->limit(20)->get();

        return [
            'open_reports' => array_sum($byReason),
            'open_reports_by_reason' => $byReason,
            'reports_total' => DB::table('content_reports')->where('subject_user_id', $user->id)->count(),
            'active_restrictions' => $restrictions->filter(fn (UserRestriction $r) => $r->isActive())->count(),
            'restrictions' => $restrictions->map(fn (UserRestriction $r) => [
                'uuid' => $r->uuid,
                'kind' => $r->kind->value,
                'reason' => $r->reason,
                'starts_at' => $r->starts_at?->toIso8601String(),
                'ends_at' => $r->ends_at?->toIso8601String(),
                'lifted_at' => $r->lifted_at?->toIso8601String(),
                'active' => $r->isActive(),
            ])->values()->all(),
            'restriction_kinds' => [RestrictionKind::Community->value, RestrictionKind::Messaging->value],
        ];
    }

    /**
     * A verification request. `$admin` adds the advocate, the reviewer and the re-verification details.
     *
     * @return array<string, mixed>
     */
    public function verificationRequest(AdvocateVerificationRequest $request, bool $admin = false, bool $documentsLoaded = true): array
    {
        $payload = [
            'uuid' => $request->uuid,
            'method' => 'manual',
            'status' => $request->status->value,
            'bar_council' => $request->bar_council,
            'enrollment_number' => $request->enrollment_number,
            'enrollment_date' => $request->enrollment_date?->toDateString(),
            'name_on_roll' => $request->name_on_roll,
            'note' => $request->note,
            'info_request' => $request->info_request,
            'info_requested_at' => $request->info_requested_at?->toIso8601String(),
            'decision_reason' => $request->decision_reason,
            'decided_at' => $request->decided_at?->toIso8601String(),
            'cancelled_at' => $request->cancelled_at?->toIso8601String(),
            'reverification' => $request->reverification_at === null ? null : [
                'reason' => $request->reverification_reason,
                'required_at' => $request->reverification_at->toIso8601String(),
            ],
            'submitted_at' => $request->submitted_at?->toIso8601String(),
            'documents' => $documentsLoaded
                ? $request->documents->map(fn (AdvocateVerificationDocument $d) => $this->verificationDocument($d))->values()->all()
                : null,
        ];
        if ($admin) {
            $user = $request->user;
            $payload['advocate'] = $user === null ? null : [
                ...$this->account($user),
                'verification_status' => $user->advocateProfile?->verification_status?->value ?? 'unverified',
                'profile_enrollment_number' => $user->advocateProfile?->enrollment_number,
                'profile_bar_council' => $user->advocateProfile?->bar_council,
            ];
            $payload['decided_by'] = $request->decider === null ? null : ['uuid' => $request->decider->uuid, 'name' => $request->decider->name];
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    public function verificationDocument(AdvocateVerificationDocument $document): array
    {
        return [
            'uuid' => $document->uuid,
            'kind' => $document->kind->value,
            'original_name' => $document->original_name,
            'mime_type' => $document->mime_type,
            'size_bytes' => $document->size_bytes,
            'uploaded_at' => $document->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function deletionRequest(AccountDeletionRequest $request, bool $admin = false): array
    {
        $payload = [
            'uuid' => $request->uuid,
            'status' => $request->status->value,
            'reason' => $request->reason,
            'response' => $request->response,
            'requested_at' => $request->created_at?->toIso8601String(),
            'decided_at' => $request->decided_at?->toIso8601String(),
            'cancelled_at' => $request->cancelled_at?->toIso8601String(),
            'erases_data' => false,
        ];
        if ($admin) {
            $payload['role'] = $request->role;
            $payload['account'] = $request->user === null ? null : $this->account($request->user);
            $payload['decided_by'] = $request->decider === null ? null : ['uuid' => $request->decider->uuid, 'name' => $request->decider->name];
        }

        return $payload;
    }
}
