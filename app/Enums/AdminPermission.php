<?php

namespace App\Enums;

/**
 * Phase 16 (docs/ADMIN_ROLES_AND_PERMISSIONS.md): the only list of Super Admin console permissions.
 * Keys are `<module>.<action>`. Admin roles store lists of these keys; the Owner Admin holds them all.
 * Routes check them with `admin:<key>` (or `admin:<module>`: view for reads, edit for writes).
 */
enum AdminPermission: string
{
    case DashboardView = 'dashboard.view';

    case AdvocatesView = 'advocates.view';
    case AdvocatesEdit = 'advocates.edit';
    case AdvocatesSuspend = 'advocates.suspend';
    case AdvocatesExport = 'advocates.export';

    case VerificationView = 'verification.view';
    case VerificationApprove = 'verification.approve';

    case ClientsView = 'clients.view';
    case ClientsEdit = 'clients.edit';
    case ClientsSuspend = 'clients.suspend';
    case ClientsExport = 'clients.export';

    case AdminsView = 'admins.view';
    case AdminsCreate = 'admins.create';
    case AdminsEdit = 'admins.edit';
    case AdminsSuspend = 'admins.suspend';

    case RolesView = 'roles.view';
    case RolesEdit = 'roles.edit';

    case FeaturesView = 'features.view';
    case FeaturesEdit = 'features.edit';

    case ComplimentaryView = 'complimentary.view';
    case ComplimentaryCreate = 'complimentary.create';
    case ComplimentaryEdit = 'complimentary.edit';

    case AiView = 'ai.view';
    case AiEdit = 'ai.edit';

    case AnnouncementsView = 'announcements.view';
    case AnnouncementsCreate = 'announcements.create';
    case AnnouncementsEdit = 'announcements.edit';
    case AnnouncementsDelete = 'announcements.delete';

    case ModerationView = 'moderation.view';
    case ModerationEdit = 'moderation.edit';
    case ModerationSuspend = 'moderation.suspend';

    case SupportView = 'support.view';
    case SupportEdit = 'support.edit';

    case FeedbackView = 'feedback.view';
    case FeedbackEdit = 'feedback.edit';

    case LegalView = 'legal.view';
    case LegalCreate = 'legal.create';
    case LegalEdit = 'legal.edit';
    case LegalApprove = 'legal.approve';

    case CourtsView = 'courts.view';
    case CourtsCreate = 'courts.create';
    case CourtsEdit = 'courts.edit';

    case CmsView = 'cms.view';
    case CmsEdit = 'cms.edit';
    case CmsApprove = 'cms.approve';

    case AuditView = 'audit.view';
    case AuditExport = 'audit.export';

    case BillingView = 'billing.view';
    case BillingEdit = 'billing.edit';

    // Phase 17: business, subscriptions, payments and analytics (docs/PHASE_17_PLAN.md D19).
    case PlansView = 'plans.view';
    case PlansEdit = 'plans.edit';

    case SubscriptionsView = 'subscriptions.view';
    case SubscriptionsEdit = 'subscriptions.edit';

    case CouponsView = 'coupons.view';
    case CouponsEdit = 'coupons.edit';

    case PaymentsView = 'payments.view';
    case PaymentsEdit = 'payments.edit';
    case PaymentsRefund = 'payments.refund';
    case PaymentsExport = 'payments.export';

    case InvoicesView = 'invoices.view';
    case InvoicesExport = 'invoices.export';

    case ReferralsView = 'referrals.view';
    case ReferralsEdit = 'referrals.edit';

    case AnalyticsView = 'analytics.view';
    case AnalyticsExport = 'analytics.export';

    case ExpensesView = 'expenses.view';
    case ExpensesEdit = 'expenses.edit';
    case ExpensesExport = 'expenses.export';

    case ReportsView = 'reports.view';
    case ReportsEdit = 'reports.edit';

    // Phase 18: remote configuration and platform control (docs/PHASE_18_PLAN.md D11).
    case AppControlView = 'app_control.view';
    case AppControlEdit = 'app_control.edit';

    case FeatureBoardView = 'feature_board.view';
    case FeatureBoardEdit = 'feature_board.edit';

    case NotificationsView = 'notifications.view';
    case NotificationsCreate = 'notifications.create';
    case NotificationsSend = 'notifications.send';

    case IntegrationsView = 'integrations.view';
    case IntegrationsEdit = 'integrations.edit';

    // Phase 19: security center and system operations (docs/PHASE_19_PLAN.md D13).
    case SecurityView = 'security.view';
    case SecurityEdit = 'security.edit';

    case SystemView = 'system.view';
    case SystemEdit = 'system.edit';

    public function module(): string
    {
        return explode('.', $this->value, 2)[0];
    }

    public function action(): string
    {
        return explode('.', $this->value, 2)[1];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $p) => $p->value, self::cases());
    }

    /** @return list<string> */
    public static function modules(): array
    {
        return array_values(array_unique(array_map(fn (self $p) => $p->module(), self::cases())));
    }

    /**
     * Preset roles (D2). They are created when missing and can be edited afterwards; custom roles are added
     * by an admin with `roles.edit`. Keys stay stable; names are translated (`admin.roles.presets.<key>`).
     *
     * @return array<string, list<string>>
     */
    public static function presets(): array
    {
        $all = self::values();
        $pick = fn (array $modules, array $except = []) => array_values(array_filter(
            $all,
            fn (string $p) => in_array(explode('.', $p)[0], $modules, true) && ! in_array($p, $except, true),
        ));

        return [
            'super_admin' => $all,
            'support_admin' => [
                'dashboard.view', 'advocates.view', 'clients.view', 'clients.edit', 'support.view', 'support.edit',
                'feedback.view', 'feedback.edit', 'announcements.view', 'cms.view', 'feature_board.view', 'notifications.view',
                'security.view',
            ],
            'verification_admin' => ['dashboard.view', 'advocates.view', 'verification.view', 'verification.approve'],
            'community_moderator' => ['dashboard.view', ...$pick(['moderation']), 'advocates.view'],
            'finance_admin' => ['dashboard.view', ...$pick(['billing', 'complimentary', 'plans', 'subscriptions', 'coupons', 'payments', 'invoices', 'referrals', 'analytics', 'expenses', 'reports']), 'advocates.view'],
            'content_manager' => ['dashboard.view', ...$pick(['announcements', 'cms', 'legal', 'notifications', 'feature_board'])],
            'technical_admin' => ['dashboard.view', ...$pick(['ai', 'features', 'courts', 'app_control', 'integrations', 'system']), 'feature_board.view', 'audit.view', 'security.view'],
        ];
    }
}
