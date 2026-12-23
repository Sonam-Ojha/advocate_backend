<?php

namespace App\Enums;

/**
 * Premium features a subscription plan can include (Phase 11; Phase 17 D3). Cases, clients, documents, hearings and
 * tasks are part of every valid subscription. Each feature here is enforced on the server by
 * App\Http\Middleware\EnsureSubscriptionAccess (route name → feature). Keys no longer listed here (e.g. `networking`)
 * may still be stored in plans and are ignored on read (SubscriptionPlan::featureKeys).
 */
enum PlanFeature: string
{
    /** General AI assistant conversations. */
    case AiAssistant = 'ai_assistant';
    /** Case and document AI (case assistant, document analysis and Q&A). */
    case LegalAi = 'legal_ai';
    /** Creating chambers and inviting members. */
    case Chambers = 'chambers';
    // Phase 14: writing in the advocate community (chat with clients and colleagues is always included).
    case Community = 'community';
    /** Phase 17: creating chat groups. */
    case Groups = 'groups';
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
