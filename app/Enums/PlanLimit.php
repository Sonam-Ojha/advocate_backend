<?php

namespace App\Enums;

/**
 * Usage limits a subscription plan can set (Phase 11; Phase 17 D3). A missing / null limit means "no limit from the
 * plan". Enforced by App\Services\Billing\PlanLimits (records, storage), the DocumentFile rule (upload size) and
 * App\Services\Ai\AiUsage (AI requests and tokens).
 */
enum PlanLimit: string
{
    case AiDailyRequests = 'ai_daily_requests';
    case AiMonthlyRequests = 'ai_monthly_requests';
    /** Cases that are not archived and where the advocate is the responsible advocate. */
    case ActiveCases = 'active_cases';
    /** Clients that are not archived and where the advocate is the responsible advocate. */
    case Clients = 'clients';
    /** Phase 17: megabytes of document versions the advocate uploaded. */
    case StorageMb = 'storage_mb';
    /** Phase 17: largest single document upload in megabytes (lower of this and the platform limit). */
    case UploadMb = 'upload_mb';
    /** Phase 17: AI tokens this month (lower of this and the platform / per-user limit). */
    case AiMonthlyTokens = 'ai_monthly_tokens';
    /** Phase 17: members (and pending invitations) of the chambers the advocate owns, the owner not counted. */
    case ChamberMembers = 'chamber_members';
    /** Phase 17: junior advocates (MembershipRole::JuniorAdvocate) in those chambers, pending invitations included. */
    case JuniorAdvocates = 'junior_advocates';
    /** Phase 17: active chat groups the advocate created. */
    case Groups = 'groups';
    /** Phase 17: case referrals the advocate sent this calendar month (billing timezone). */
    case CaseReferralsMonthly = 'case_referrals_monthly';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $l) => $l->value, self::cases());
    }
}
