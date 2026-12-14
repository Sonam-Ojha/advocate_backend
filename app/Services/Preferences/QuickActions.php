<?php

namespace App\Services\Preferences;

use App\Enums\ChamberPermission;
use App\Enums\DashboardModule;
use App\Enums\Permission;
use App\Enums\PlanFeature;

/**
 * Quick action registry (Phase 15, D4). Each action mirrors the checks of the endpoint it opens:
 * the feature switch, the account permission, a practice, the member's ChamberPermission and the
 * subscription (read-only mode or a premium feature the plan lacks). The server decides; the
 * clients only hide or disable an action. Only advocates have quick actions.
 */
class QuickActions
{
    /** Every action, in catalogue order. */
    public const CATALOGUE = [
        'new_case', 'add_client', 'schedule_hearing', 'upload_document', 'add_task', 'add_case_note',
        'record_income', 'record_expense', 'record_payment', 'new_message', 'create_reminder',
        'ask_legal_ai', 'edit_profile',
    ];

    /** The selection before the advocate changes it (the Phase 04–14 dashboard order). */
    public const DEFAULT_SELECTION = [
        'edit_profile', 'new_case', 'add_client', 'schedule_hearing', 'add_task', 'upload_document',
        'ask_legal_ai', 'new_message',
    ];

    /** @return array<int, string> */
    public function keys(string $role): array
    {
        return $role === Capabilities::ADVOCATE ? self::CATALOGUE : [];
    }

    /** @return array<int, string> */
    public function defaults(string $role): array
    {
        return $role === Capabilities::ADVOCATE ? self::DEFAULT_SELECTION : [];
    }

    /**
     * Availability of one action for this person.
     *
     * @return array{key: string, available: bool, module: string|null, reason: string|null}
     */
    public function describe(string $key, Capabilities $can): array
    {
        $finance = ['feature' => 'billing', 'practice' => true, 'chamber' => ChamberPermission::ManageFinances, 'write' => true, 'plan' => PlanFeature::Finance];

        $check = match ($key) {
            'new_case' => $can->check(DashboardModule::Cases, ['practice' => true, 'chamber' => ChamberPermission::ManageCases, 'write' => true]),
            'add_client' => $can->check(DashboardModule::Clients, ['practice' => true, 'chamber' => ChamberPermission::ManageCases, 'write' => true]),
            'add_case_note' => $can->check(DashboardModule::Cases, ['practice' => true, 'chamber' => ChamberPermission::ManageCases, 'write' => true]),
            'schedule_hearing' => $can->check(DashboardModule::Hearings, ['practice' => true, 'chamber' => ChamberPermission::ManageHearings, 'write' => true]),
            'upload_document' => $can->check(DashboardModule::Documents, ['practice' => true, 'chamber' => ChamberPermission::UploadDocuments, 'write' => true]),
            // Any member may create a task in the practice; a reminder is a task with a due date (and its reminder).
            'add_task', 'create_reminder' => $can->check(DashboardModule::Tasks, ['practice' => true, 'write' => true]),
            'record_income', 'record_expense', 'record_payment' => $can->check(DashboardModule::Billing, $finance),
            'new_message' => $can->check(DashboardModule::Messaging, ['feature' => 'messaging', 'write' => true]),
            'ask_legal_ai' => $can->check(DashboardModule::LegalAi, [
                'feature' => 'ai_assistant', 'permission' => Permission::UseAiAssistant, 'write' => true, 'plan' => PlanFeature::AiAssistant,
            ]),
            default => $can->check(null),
        };

        return ['key' => $key, ...$check];
    }

    /**
     * The stored selection cleaned against the registry (unknown keys dropped, no duplicates);
     * null = the default selection.
     *
     * @param  array<int, mixed>|null  $stored
     * @return array<int, string>
     */
    public function selection(string $role, ?array $stored): array
    {
        if ($stored === null) {
            return $this->defaults($role);
        }

        return array_values(array_unique(array_filter($stored, fn ($key) => is_string($key) && in_array($key, $this->keys($role), true))));
    }

    /** @return array<int, array{key: string, available: bool, module: string|null, reason: string|null}> */
    public function catalogue(Capabilities $can): array
    {
        return array_map(fn (string $key) => $this->describe($key, $can), $this->keys($can->role));
    }
}
