<?php

namespace App\Enums;

/**
 * What a member may do inside a practice (chamber, firm or independent
 * practice). Checked by the backend on every request through
 * PracticeContext::can() / PracticeAccess::authorize(). The order is the
 * order shown in the roles matrix.
 */
enum ChamberPermission: string
{
    case ViewAll = 'practice.view_all';
    case ManageCases = 'cases.manage';
    case AssignWork = 'work.assign';
    case ManageHearings = 'hearings.manage';
    case UploadDocuments = 'documents.upload';
    case ShareDocuments = 'documents.share';
    case RestrictedDocuments = 'documents.restricted';
    case InviteMembers = 'members.invite';
    case ManageMembers = 'members.manage';
    case ViewStatistics = 'chamber.statistics';
    case ViewAudit = 'audit.view';
    case ReminderSettings = 'reminders.settings';
    /** Phase 13: see the practice's fees, payments, income, expenses and reports. */
    case ViewFinances = 'finances.view';
    /** Phase 13: create and change fees, record payments, income and expenses. */
    case ManageFinances = 'finances.manage';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $p) => $p->value, self::cases());
    }
}
