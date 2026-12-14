<?php

namespace App\Services\Billing;

use App\Enums\ChamberInvitationStatus;
use App\Enums\ConversationType;
use App\Enums\MembershipRole;
use App\Enums\MembershipStatus;
use App\Enums\OrganizationType;
use App\Enums\PlanLimit;
use App\Models\Client;
use App\Models\LegalCase;
use App\Models\User;
use App\Services\Ai\AiUsage;
use App\Support\Api\ApiResponse;
use App\Support\UploadLimits;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

/**
 * Plan usage limits (Phase 11; Phase 17 D3): what an advocate uses of each PlanLimit, counted on the backend only
 * (counts and sizes, never record contents), the 402 `plan_limit_reached` check and the `GET /billing/usage` summary.
 * Existing records are never removed or hidden when a limit is reached: only new ones are refused.
 */
class PlanLimits
{
    private const MB = 1048576;

    public function __construct(private readonly BillingSettings $settings) {}

    public function used(User $user, PlanLimit $limit): ?int
    {
        return match ($limit) {
            PlanLimit::ActiveCases => LegalCase::query()->where('advocate_id', $user->id)->whereNull('archived_at')->count(),
            PlanLimit::Clients => Client::query()->where('advocate_id', $user->id)->whereNull('archived_at')->count(),
            PlanLimit::StorageMb => (int) ceil($this->storageBytes($user) / self::MB),
            PlanLimit::ChamberMembers => $this->chamberSeats($user, null),
            PlanLimit::JuniorAdvocates => $this->chamberSeats($user, MembershipRole::JuniorAdvocate),
            PlanLimit::Groups => DB::table('conversations')->where('created_by', $user->id)
                ->where('type', ConversationType::Group->value)->where('status', 'active')->count(),
            PlanLimit::CaseReferralsMonthly => DB::table('case_referrals')->where('from_user_id', $user->id)
                ->where('created_at', '>=', CarbonImmutable::now()->setTimezone($this->settings->timezone())->startOfMonth()->utc())->count(),
            PlanLimit::AiDailyRequests, PlanLimit::AiMonthlyRequests, PlanLimit::AiMonthlyTokens => $this->aiUsed($user, $limit),
            PlanLimit::UploadMb => null,
        };
    }

    /** Bytes of every document version the advocate uploaded (archived documents included: they still take space). */
    public function storageBytes(User $user): int
    {
        return (int) DB::table('document_versions')->where('uploaded_by', $user->id)->sum('size_bytes');
    }

    /** Stops the request with 402 plan_limit_reached when the plan's limit is used up (`$adding` = how many the write adds). */
    public function ensureRoom(User $user, AccessState $state, PlanLimit $limit, int $adding = 1): void
    {
        $allowed = $state->limit($limit);
        if ($allowed === null) {
            return;
        }

        $used = (int) $this->used($user, $limit);
        if ($used + $adding > $allowed) {
            throw $this->refusal($limit, $allowed, $used);
        }
    }

    /** Stops an upload that would take the advocate's documents past `storage_mb`. */
    public function ensureStorage(User $user, AccessState $state, int $incomingBytes): void
    {
        $allowed = $state->limit(PlanLimit::StorageMb);
        if ($allowed === null || $incomingBytes <= 0) {
            return;
        }
        $usedBytes = $this->storageBytes($user);
        if ($usedBytes + $incomingBytes > $allowed * self::MB) {
            throw $this->refusal(PlanLimit::StorageMb, $allowed, (int) ceil($usedBytes / self::MB));
        }
    }

    /**
     * Used / limit / remaining for every limit (`GET /billing/usage`). Counts only; AI limits are the effective ones
     * (the lower of the plan's and the platform / per-user limits, with admin adjustments), as AiUsage applies them.
     *
     * @return array<string, array{used: ?int, limit: ?int, remaining: ?int}>
     */
    public function usage(User $user, AccessState $state): array
    {
        $ai = app(AiUsage::class);
        $aiLimits = $ai->limits($user);
        $usage = [];
        foreach (PlanLimit::cases() as $limit) {
            $allowed = match ($limit) {
                PlanLimit::AiDailyRequests => $aiLimits['daily_request_limit'],
                PlanLimit::AiMonthlyRequests => $aiLimits['monthly_request_limit'],
                PlanLimit::AiMonthlyTokens => $aiLimits['monthly_token_limit'],
                PlanLimit::UploadMb => $this->uploadLimitMb($state),
                default => $state->enforced ? $state->limit($limit) : null,
            };
            $allowed = $allowed === null ? null : (int) $allowed;
            $used = $this->used($user, $limit);
            $usage[$limit->value] = [
                'used' => $used,
                'limit' => $allowed,
                'remaining' => $allowed === null || $used === null ? null : max(0, $allowed - $used),
            ];
        }

        return $usage;
    }

    /** Largest single upload in MB for this advocate: the lower of the platform limit and the plan's `upload_mb`. */
    public function uploadLimitMb(?AccessState $state): int
    {
        $platform = UploadLimits::mb('documents');
        $plan = $state !== null && $state->enforced ? $state->limit(PlanLimit::UploadMb) : null;

        return $plan === null ? $platform : max(0, min($platform, $plan));
    }

    private function aiUsed(User $user, PlanLimit $limit): int
    {
        $ai = app(AiUsage::class);
        $windows = $ai->windows();

        return match ($limit) {
            PlanLimit::AiDailyRequests => $ai->usedSince($user, $windows['day_start'])['requests'],
            PlanLimit::AiMonthlyRequests => $ai->usedSince($user, $windows['month_start'])['requests'],
            default => $ai->usedSince($user, $windows['month_start'])['tokens'],
        };
    }

    /** Members (owner not counted) and pending invitations of the chambers the advocate owns, optionally of one role. */
    private function chamberSeats(User $user, ?MembershipRole $role): int
    {
        $chambers = DB::table('organizations')->where('owner_id', $user->id)->where('type', OrganizationType::Chamber->value)->pluck('id');
        if ($chambers->isEmpty()) {
            return 0;
        }
        $members = DB::table('organization_user')->whereIn('organization_id', $chambers)->where('user_id', '!=', $user->id)
            ->whereIn('status', [MembershipStatus::Active->value, MembershipStatus::Invited->value])
            ->when($role, fn ($q) => $q->where('role', $role->value))->count();
        $pending = DB::table('chamber_invitations')->whereIn('organization_id', $chambers)
            ->where('status', ChamberInvitationStatus::Pending->value)->where('expires_at', '>', now())
            ->when($role, fn ($q) => $q->where('role', $role->value))->count();

        return $members + $pending;
    }

    private function refusal(PlanLimit $limit, int $allowed, int $used): HttpResponseException
    {
        return new HttpResponseException(ApiResponse::error(
            __('billing.errors.plan_limit_reached'), 'plan_limit_reached', 402, null, [],
            ['limit' => $limit->value, 'allowed' => $allowed, 'used' => $used],
        ));
    }
}
