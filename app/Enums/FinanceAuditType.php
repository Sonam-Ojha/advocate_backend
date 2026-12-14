<?php

namespace App\Enums;

/** Audit entries of money operations (Phase 13). Stored as {type, properties}. */
enum FinanceAuditType: string
{
    case FeeCreated = 'fee_created';
    case FeeUpdated = 'fee_updated';
    case FeeIssued = 'fee_issued';
    case FeeCancelled = 'fee_cancelled';
    case FeeDeleted = 'fee_deleted';
    case PaymentRecorded = 'payment_recorded';
    case PaymentVoided = 'payment_voided';
    case AdvanceApplied = 'advance_applied';
    case EntryCreated = 'entry_created';
    case EntryUpdated = 'entry_updated';
    case EntryDeleted = 'entry_deleted';
    case FileAdded = 'file_added';
    case FileRemoved = 'file_removed';
    case SettingsUpdated = 'settings_updated';
    case ReportExported = 'report_exported';
    case ReminderSent = 'reminder_sent';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
