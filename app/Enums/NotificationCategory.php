<?php

namespace App\Enums;

/**
 * What a notification is about; users choose channels per category.
 * Client messaging (chat) is Phase 14 and not a category here.
 */
enum NotificationCategory: string
{
    /** Automatic reminders before a hearing. */
    case HearingReminders = 'hearing_reminders';
    /** A hearing was scheduled, moved, adjourned or cancelled (clients). */
    case HearingUpdates = 'hearing_updates';
    /** Chamber invitations, membership changes and work assigned to you (advocates, Phase 08). */
    case ChamberUpdates = 'chamber_updates';
    /** Subscription expiry reminders, payments and access changes (advocates, Phase 11). */
    case Subscription = 'subscription';
    /**
     * Retired with the advocate network: never offered or sent any more. Kept only so stored preferences and the delivery
     * history of this category still load (the models cast `category` to this enum).
     */
    case NetworkUpdates = 'network_updates';
    /**
     * Retired with client fees and accounts: never offered or sent any more. Kept only so stored preferences and the delivery
     * history of this category still load (the models cast `category` to this enum).
     */
    case FeeUpdates = 'fee_updates';
    // Phase 14: new chat messages (push only; never the message text) and community / group activity.
    case Messages = 'messages';
    case Community = 'community';
    /** Account matters from the platform team: verification, support replies, access changes, admin invitations (Phase 16). */
    case AccountUpdates = 'account_updates';

    /** @return array<int, self> */
    public static function forRole(bool $advocate): array
    {
        return $advocate ? [self::HearingReminders, self::ChamberUpdates, self::Subscription, self::Messages, self::Community, self::AccountUpdates]
            : [self::HearingReminders, self::HearingUpdates, self::Messages, self::AccountUpdates];
    }
}
