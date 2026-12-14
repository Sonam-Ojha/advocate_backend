<?php

namespace App\Enums;

/**
 * Premium features a subscription plan can include (Phase 11; Phase 17 D3). Cases, clients, documents, hearings and
 * tasks are part of every valid subscription. Each feature here is enforced on the server by
 * App\Http\Middleware\EnsureSubscriptionAccess (route name → feature). D3's "network" is the existing `networking` key
 * (kept: stored in plans, payments and both apps).
 */
enum PlanFeature: string
{
    /** General AI assistant conversations. */
    case AiAssistant = 'ai_assistant';
    /** Case and document AI (case assistant, document analysis and Q&A). */
    case LegalAi = 'legal_ai';
    /** Creating chambers and inviting members. */
    case Chambers = 'chambers';
    /** Phase 13: connection requests and case referrals (the profile and search stay open). */
    case Networking = 'networking';
    /** Phase 13: client fees, payments, income and expenses. */
    case Finance = 'finance';
    // Phase 14: writing in the advocate community (chat with clients and colleagues is always included).
    case Community = 'community';
    /** Phase 17: court records, cause list and live board reports (writes). */
    case CourtTracker = 'court_tracker';
    /** Phase 17: creating chat groups. */
    case Groups = 'groups';
    /** Phase 17: sending and accepting case referrals (on top of networking). */
    case CaseReferrals = 'case_referrals';
    /** Phase 17: the finance report and the finance export. */
    case FinanceReports = 'finance_reports';
    /** Phase 17: advanced practice analytics (no advocate route yet: reserved, enforced when a route exists). */
    case AdvancedAnalytics = 'advanced_analytics';
    /** Phase 17: browsing the legal knowledge base (AI library). */
    case LegalKnowledge = 'legal_knowledge';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $f) => $f->value, self::cases());
    }
}
