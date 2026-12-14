<?php

namespace App\Enums;

/**
 * Permission names follow "<area>.<resource>.<action>".
 * Module permissions (cases.view, cases.create, ...) are added with each module.
 */
enum Permission: string
{
    case AccessAdminPanel = 'portal.admin.access';
    case AccessAdvocatePortal = 'portal.advocate.access';
    case AccessClientPortal = 'portal.client.access';

    // Phase 09: AI integration.
    case ManageAi = 'admin.ai.manage';
    case UseAiAssistant = 'ai.assistant.use';

    // Phase 11: subscriptions, complimentary access and payments.
    case ManageBilling = 'admin.billing.manage';

    // Phase 12: court data providers, court directory, board reporters.
    case ManageCourts = 'admin.courts.manage';

    // Phase 14: community moderation (reports, content removal, warnings, restrictions, suspensions).
    case ModerateCommunity = 'admin.community.moderate';
}
