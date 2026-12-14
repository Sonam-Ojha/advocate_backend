<?php

namespace App\Enums;

/** Entries of the billing audit log (billing_audit_logs.type, Phase 11). */
enum BillingAuditType: string
{
    case PlanCreated = 'plan_created';
    case PlanUpdated = 'plan_updated';
    case PlanActivated = 'plan_activated';
    case PlanDeactivated = 'plan_deactivated';
    case SettingsUpdated = 'settings_updated';
    case TrialStarted = 'trial_started';
    case SubscriptionActivated = 'subscription_activated';
    case SubscriptionExtended = 'subscription_extended';
    case ComplimentaryGranted = 'complimentary_granted';
    case ComplimentaryExtended = 'complimentary_extended';
    case ComplimentaryChanged = 'complimentary_changed';
    case ComplimentaryReactivated = 'complimentary_reactivated';
    case ComplimentaryRevoked = 'complimentary_revoked';
    case PaymentCreated = 'payment_created';
    case PaymentSucceeded = 'payment_succeeded';
    case PaymentFailed = 'payment_failed';
    case DataExported = 'data_exported';
    // Phase 17 group A (docs/SUBSCRIPTION_MANAGEMENT.md).
    case PlanDuplicated = 'plan_duplicated';
    case PlanArchived = 'plan_archived';
    case PlanStatusChanged = 'plan_status_changed';
    case PlanVersionCreated = 'plan_version_created';
    case PlanInvitationCreated = 'plan_invitation_created';
    case PlanInvitationRevoked = 'plan_invitation_revoked';
    case SubscriptionStatusChanged = 'subscription_status_changed';
    case TrialExtended = 'trial_extended';
    case TrialRefused = 'trial_refused';
    case PlanChangeScheduled = 'plan_change_scheduled';
    case PlanChangeCancelled = 'plan_change_cancelled';
    case PlanChangeApplied = 'plan_change_applied';
    case CancelRequested = 'cancel_requested';
    case CancelUndone = 'cancel_undone';
    case SubscriptionSuspended = 'subscription_suspended';
    case SubscriptionUnsuspended = 'subscription_unsuspended';
    case FreePlanActivated = 'free_plan_activated';
    case SubscriptionSettingsUpdated = 'subscription_settings_updated';
    case PaidModeScheduled = 'paid_mode_scheduled';
    case PaidModeCancelled = 'paid_mode_cancelled';
    case PaidModeStarted = 'paid_mode_started';
    // Phase 17 group B (docs/PAYMENT_ARCHITECTURE.md).
    case PaymentCancelled = 'payment_cancelled';
    case PaymentPending = 'payment_pending';
    case PaymentReconciled = 'payment_reconciled';
    case WebhookRefused = 'webhook_refused';
    case CouponCreated = 'coupon_created';
    case CouponUpdated = 'coupon_updated';
    case CouponReserved = 'coupon_reserved';
    case CouponReleased = 'coupon_released';
    case RefundRequested = 'refund_requested';
    case RefundPending = 'refund_pending';
    case RefundSucceeded = 'refund_succeeded';
    case RefundFailed = 'refund_failed';
    case DisputeRecorded = 'dispute_recorded';
    case DisputeUpdated = 'dispute_updated';
    case InvoiceSettingsUpdated = 'invoice_settings_updated';
    case ReminderSettingsUpdated = 'reminder_settings_updated';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $t) => $t->value, self::cases());
    }
}
