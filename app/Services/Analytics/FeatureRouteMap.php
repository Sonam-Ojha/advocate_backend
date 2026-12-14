<?php

namespace App\Services\Analytics;

use App\Enums\UsageFeature;
use Illuminate\Http\Request;

/**
 * Route name → product feature for the usage counters (Phase 17, D14). The longest matching prefix wins; a route that matches
 * nothing (account, auth, notifications, admin console, polling) is not counted. Only the route name is read, never the
 * parameters, query or body (the one exception: whether a preferences change touches the dashboard layout or quick actions).
 */
final class FeatureRouteMap
{
    /** Polling and housekeeping routes that would only inflate the counters. */
    private const IGNORED = [
        'api.v1.chat.heartbeat',
        'api.v1.chat.unread',
        'api.v1.ai.status',
        'api.v1.ai.usage',
    ];

    /** @var array<string, UsageFeature> prefix => feature (sorted longest first on use) */
    private const PREFIXES = [
        'api.v1.cases.' => UsageFeature::Cases,
        'api.v1.my.cases.' => UsageFeature::Cases,
        'api.v1.cases.court.' => UsageFeature::CourtTracker,
        'api.v1.cases.cause-list' => UsageFeature::CourtTracker,
        'api.v1.cases.hearings.' => UsageFeature::Hearings,
        'api.v1.cases.documents.' => UsageFeature::Documents,
        'api.v1.cases.document-folders.' => UsageFeature::Documents,
        'api.v1.clients.' => UsageFeature::Clients,
        'api.v1.hearings.' => UsageFeature::Hearings,
        'api.v1.my.hearings' => UsageFeature::Hearings,
        // Tasks and reminder settings belong to the Phase 07 "hearings, tasks and reminders" module.
        'api.v1.tasks.' => UsageFeature::Hearings,
        'api.v1.reminder-settings.' => UsageFeature::Hearings,
        'api.v1.documents.' => UsageFeature::Documents,
        'api.v1.my.documents.' => UsageFeature::Documents,
        'api.v1.ai.conversations.' => UsageFeature::AiAssistant,
        'api.v1.ai.library.' => UsageFeature::LegalKnowledge,
        'api.v1.courts.' => UsageFeature::CourtTracker,
        'api.v1.chat.' => UsageFeature::Chat,
        'api.v1.chat.groups.' => UsageFeature::Groups,
        'api.v1.community.' => UsageFeature::Community,
        'api.v1.network.' => UsageFeature::Network,
        'api.v1.referrals.' => UsageFeature::CaseReferrals,
        'api.v1.finance.' => UsageFeature::Finance,
        'api.v1.my.fees.' => UsageFeature::Finance,
        'api.v1.my.payments.' => UsageFeature::Finance,
        'api.v1.search' => UsageFeature::Search,
    ];

    /** @var list<string>|null */
    private static ?array $sorted = null;

    public static function featureFor(?string $routeName, ?Request $request = null): ?UsageFeature
    {
        if ($routeName === null || $routeName === '' || in_array($routeName, self::IGNORED, true)) {
            return null;
        }
        if ($routeName === 'api.v1.account.preferences.reset') {
            return UsageFeature::DashboardCustomization;
        }
        if ($routeName === 'api.v1.account.preferences.update') {
            return $request !== null && ($request->has('dashboard') || $request->has('quick_actions'))
                ? UsageFeature::DashboardCustomization : null;
        }

        if (self::$sorted === null) {
            $keys = array_keys(self::PREFIXES);
            usort($keys, fn (string $a, string $b) => strlen($b) <=> strlen($a));
            self::$sorted = $keys;
        }
        foreach (self::$sorted as $prefix) {
            if (str_starts_with($routeName.'.', $prefix) || str_starts_with($routeName, $prefix)) {
                return self::PREFIXES[$prefix];
            }
        }

        return null;
    }
}
