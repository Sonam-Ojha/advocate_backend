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

}
