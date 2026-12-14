<?php

namespace App\Services\Preferences;

use App\Enums\ChamberPermission;
use App\Enums\DashboardModule;
use App\Enums\Permission;
use App\Enums\PlanFeature;

/**
 * Dashboard widget registry per role (Phase 15, D3). A layout is an ordered list of
 * {key, visible}; the server drops unknown keys, appends widgets the stored layout does not
 * have yet and reports widgets the person may not use (available false + module + reason). The
 * data still comes from GET /dashboard/advocate and /dashboard/client: each key maps onto a part
 * of that payload (see SOURCES).
 */
class DashboardWidgets
{
    public const ADVOCATE = [
        'today_hearings', 'upcoming_hearings', 'active_cases', 'pending_tasks', 'recent_clients', 'court_tracker',
        'income_summary', 'expense_summary', 'pending_fees', 'recent_documents', 'unread_messages', 'notifications',
        'quick_actions', 'ai_shortcuts', 'chambers', 'account_setup',
    ];

    public const CLIENT = [
        'next_hearing', 'my_cases', 'case_status', 'my_advocate', 'shared_documents', 'my_fees', 'unread_messages',
        'notifications', 'account_setup',
    ];

    /** Widget key → the part of the role's dashboard payload it shows (documentation for the clients). */
    public const SOURCES = [
        'advocate' => [
            'today_hearings' => 'widgets.hearings', 'upcoming_hearings' => 'widgets.hearings', 'active_cases' => 'widgets.cases',
            'pending_tasks' => 'widgets.tasks', 'recent_clients' => 'widgets.clients', 'court_tracker' => 'widgets.court_tracker',
            'income_summary' => 'widgets.fees', 'expense_summary' => 'widgets.fees', 'pending_fees' => 'widgets.fees',
            'recent_documents' => 'widgets.documents', 'unread_messages' => 'widgets.messages', 'notifications' => 'widgets.notifications',
            'quick_actions' => 'quick_actions', 'ai_shortcuts' => 'widgets.legal_ai', 'chambers' => 'widgets.chambers',
            'account_setup' => 'widgets.account_setup',
        ],
        'client' => [
            'next_hearing' => 'widgets.next_hearing', 'my_cases' => 'widgets.cases', 'case_status' => 'widgets.case_status',
            'my_advocate' => 'widgets.advocate', 'shared_documents' => 'widgets.documents', 'my_fees' => 'widgets.payments',
            'unread_messages' => 'widgets.messages', 'notifications' => 'widgets.notifications', 'account_setup' => 'widgets.account_setup',
        ],
    ];

    /** @return array<int, string> */
    public function keys(string $role): array
    {
        return match ($role) {
            Capabilities::ADVOCATE => self::ADVOCATE,
            Capabilities::CLIENT => self::CLIENT,
            default => [],
        };
    }

    /** @return array{available: bool, module: string|null, reason: string|null} */
    public function availability(string $key, Capabilities $can): array
    {
        if ($can->isClient()) {
            return match ($key) {
                'my_fees' => $can->check(DashboardModule::Billing, ['feature' => 'billing']),
                'unread_messages' => $can->check(DashboardModule::Messaging, ['feature' => 'messaging']),
                default => $can->check(null),
            };
        }
        $finance = ['feature' => 'billing', 'practice' => true, 'chamber' => ChamberPermission::ViewFinances];

        return match ($key) {
            'today_hearings', 'upcoming_hearings' => $can->check(DashboardModule::Hearings, ['practice' => true]),
            'active_cases' => $can->check(DashboardModule::Cases, ['practice' => true]),
            'pending_tasks' => $can->check(DashboardModule::Tasks, ['practice' => true]),
            'recent_clients' => $can->check(DashboardModule::Clients, ['practice' => true]),
            'recent_documents' => $can->check(DashboardModule::Documents, ['practice' => true]),
            'court_tracker' => $can->check(DashboardModule::CourtTracker, ['feature' => 'court_tracker', 'practice' => true]),
            'income_summary', 'expense_summary', 'pending_fees' => $can->check(DashboardModule::Billing, $finance),
            'unread_messages' => $can->check(DashboardModule::Messaging, ['feature' => 'messaging']),
            // The shortcuts start new AI conversations: a premium feature of the plan.
            'ai_shortcuts' => $can->check(DashboardModule::LegalAi, [
                'feature' => 'ai_assistant', 'permission' => Permission::UseAiAssistant, 'plan' => PlanFeature::AiAssistant,
            ]),
            'chambers' => $can->check(DashboardModule::Chambers, ['feature' => 'chambers']),
            default => $can->check(null),
        };
    }

    /**
     * The stored layout cleaned against the registry: unknown and repeated keys dropped, widgets
     * missing from it appended (visible) in registry order. null = the default layout.
     *
     * @param  array<int, mixed>|null  $stored
     * @return array<int, array{key: string, visible: bool}>
     */
    public function layout(string $role, ?array $stored): array
    {
        $keys = $this->keys($role);
        $layout = [];
        foreach ($stored ?? [] as $row) {
            $key = is_array($row) ? ($row['key'] ?? null) : null;
            if (is_string($key) && in_array($key, $keys, true) && ! isset($layout[$key])) {
                $layout[$key] = ['key' => $key, 'visible' => (bool) ($row['visible'] ?? true)];
            }
        }
        foreach ($keys as $key) {
            $layout[$key] ??= ['key' => $key, 'visible' => true];
        }

        return array_values($layout);
    }

    /**
     * @param  array<int, mixed>|null  $stored
     * @return array<int, array{key: string, visible: bool, available: bool, module: string|null, reason: string|null}>
     */
    public function describe(Capabilities $can, ?array $stored): array
    {
        return array_map(
            fn (array $row) => [...$row, ...$this->availability($row['key'], $can)],
            $this->layout($can->role, $stored),
        );
    }
}
