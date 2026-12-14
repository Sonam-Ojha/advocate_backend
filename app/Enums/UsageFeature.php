<?php

namespace App\Enums;

/**
 * Product features counted by the usage analytics (Phase 17, D14). Labels: `analytics.features.<value>`. Which API routes count
 * for which feature is App\Services\Analytics\FeatureRouteMap.
 */
enum UsageFeature: string
{
    case Cases = 'cases';
    case Clients = 'clients';
    case Hearings = 'hearings';
    case Documents = 'documents';
    case AiAssistant = 'ai_assistant';
    case LegalKnowledge = 'legal_knowledge';
    case CourtTracker = 'court_tracker';
    case Chat = 'chat';
    case Groups = 'groups';
    case Community = 'community';
    case Network = 'network';
    case CaseReferrals = 'case_referrals';
    case Finance = 'finance';
    case DashboardCustomization = 'dashboard_customization';
    case Search = 'search';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $f) => $f->value, self::cases());
    }

    public function label(): string
    {
        return __('analytics.features.'.$this->value);
    }
}
