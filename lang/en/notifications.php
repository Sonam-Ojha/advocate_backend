<?php

return [
    'account' => [
        'welcome_advocate' => [
            'title' => 'Welcome to your workspace',
            'body' => 'Your advocate account is ready. Professional verification is optional; you can add your enrolment number and bar council in Settings.',
        ],
        'welcome_client' => [
            'title' => 'Welcome',
            'body' => 'Your client account is ready. Your advocate can share case updates and documents with you here.',
        ],
        'password_changed' => [
            'title' => 'Password updated',
            'body' => 'Your password was changed and other app sign-ins were ended. If this was not you, reset your password now.',
        ],
        'password_reset' => [
            'title' => 'Password reset',
            'body' => 'Your password was reset and every app sign-in was ended. If this was not you, reset your password again.',
        ],
        'new_device' => [
            'title' => 'New sign-in on :device',
            'body' => 'Your account was signed in to the mobile app on :device. If this was not you, sign that device out in Settings.',
        ],
    ],
    'practice' => [
        'client_joined' => [
            'title' => 'Client joined',
            'body' => ':client accepted your invitation and can now follow their cases in the mobile app.',
        ],
    ],
    'fallback' => [
        'title' => 'Notification',
        'body' => '',
    ],
    // Phase 18: a campaign from the platform team; the text comes from the campaign (shown when it no longer exists).
    'platform_campaign' => [
        'title' => 'Message from the platform team',
        'body' => 'This message is no longer available.',
    ],
    // Phase 19 (D4): security notices (B1).
    'security_new_sign_in' => [
        'title' => 'New sign-in on :device',
        'body' => 'Your account was signed in on :device from a network not seen recently. If this was not you, change your password and end that session in your devices.',
    ],
    'security_failed_attempts' => [
        'title' => 'Failed sign-in attempts',
        'body' => 'There were several failed attempts to sign in to your account. If this was not you, change your password.',
    ],
    'security_alert_admin' => [
        'title' => 'High security alert',
        'body' => 'A high-severity security alert was raised. Review it in the admin console under Security → Alerts.',
    ],
    'documents' => [
        'shared' => [
            'title' => 'New document shared with you',
            'body' => 'Your advocate shared ":title" for the case ":case". Open Documents to view or download it.',
        ],
    ],
    // Phase 07. :details = "dd/mm/yyyy · time · court · courtroom · purpose".
    'hearings' => [
        'reminder' => [
            'title' => 'Hearing in :days days: :case',
            'body' => 'Upcoming hearing — :details.',
        ],
        'reminder_tomorrow' => [
            'title' => 'Hearing tomorrow: :case',
            'body' => 'Upcoming hearing — :details.',
        ],
        'scheduled' => [
            'title' => 'Hearing scheduled: :case',
            'body' => 'A hearing has been listed — :details.',
        ],
        'rescheduled' => [
            'title' => 'Hearing date changed: :case',
            'body' => 'The hearing moved from :from to :details.',
        ],
        'adjourned' => [
            'title' => 'Hearing adjourned: :case',
            'body' => 'The hearing of :from was adjourned. Next hearing — :details.',
        ],
        'adjourned_no_date' => [
            'title' => 'Hearing adjourned: :case',
            'body' => 'The hearing of :date was adjourned. Your advocate will share the next date.',
        ],
        'cancelled' => [
            'title' => 'Hearing cancelled: :case',
            'body' => 'The hearing of :date was cancelled.',
        ],
    ],
    // Phase 08. Chamber updates for advocates.
    'chambers' => [
        'invitation' => [
            'title' => 'Invitation to join :chamber',
            'body' => ':name invited you to join the chamber ":chamber". Open Chambers to accept or decline.',
        ],
        'invitation_accepted' => [
            'title' => ':name joined :chamber',
            'body' => ':name accepted the invitation and is now a member of ":chamber".',
        ],
        'invitation_rejected' => [
            'title' => 'Invitation declined',
            'body' => ':name declined the invitation to join ":chamber".',
        ],
        'removed' => [
            'title' => 'Removed from :chamber',
            'body' => 'Your membership of ":chamber" has ended. Your work there was reassigned; your own practice is not affected.',
        ],
        'role_changed' => [
            'title' => 'Your access in :chamber changed',
            'body' => 'Your role or permissions in ":chamber" were updated. Open Chambers to see them.',
        ],
        'case_assigned' => [
            'title' => 'Case assigned: :case',
            'body' => ':name assigned you to the case ":case" in ":chamber".',
        ],
        'client_assigned' => [
            'title' => 'Client assigned: :client',
            'body' => ':name made you responsible for the client ":client" in ":chamber".',
        ],
        'hearing_assigned' => [
            'title' => 'Hearing assigned: :case',
            'body' => ':name assigned you the hearing of :date in ":case" (:chamber).',
        ],
        'task_assigned' => [
            'title' => 'Task assigned: :task',
            'body' => ':name gave you the task ":task" in ":chamber".',
        ],
    ],
    // Subscriptions (Phase 11): expiry reminders, access changes and payments.
    'subscription' => [
        'expiring' => [
            'title' => 'Subscription ends in :days day(s)',
            'body' => 'Your subscription ends on :date. Renew it to keep full access.',
        ],
        'trial_expiring' => [
            'title' => 'Free trial ends in :days day(s)',
            'body' => 'Your free trial ends on :date. Choose a plan to keep full access.',
        ],
        'grace_started' => [
            'title' => 'Subscription ended: grace period started',
            'body' => 'You keep full access until :date. After that your account becomes read-only until you renew.',
        ],
        'read_only' => [
            'title' => 'Your account is now read-only',
            'body' => 'Your subscription ended on :date. You can still view and export your data, and hearing reminders continue. Renew to add or change records.',
        ],
        'trial_ended' => [
            'title' => 'Free trial ended',
            'body' => 'Your free trial ended on :date. Your account is read-only: you can view and export your data. Choose a plan to continue working.',
        ],
        'activated' => [
            'title' => 'Subscription active: :plan',
            'body' => 'Your subscription is active until :date. You have full access.',
        ],
        'extended' => [
            'title' => 'Subscription extended',
            'body' => 'Your subscription now runs until :date.',
        ],
        'payment_received' => [
            'title' => 'Payment received',
            'body' => 'We received :amount. Invoice :invoice is available under Subscription.',
        ],
        'payment_failed' => [
            'title' => 'Payment failed',
            'body' => 'Your payment for ":plan" did not go through. No money was taken for the subscription; you can try again under Subscription.',
        ],
        'complimentary_lifetime' => [
            'title' => 'Lifetime complimentary access',
            'body' => 'Your account has been given lifetime complimentary access with all premium features. No payment is needed.',
        ],
        'complimentary_temporary' => [
            'title' => 'Complimentary access until :date',
            'body' => 'Your account has complimentary access with all premium features until :date.',
        ],
        'complimentary_revoked' => [
            'title' => 'Complimentary access ended',
            'body' => 'Your complimentary access has been withdrawn. Open Subscription to see your current access.',
        ],
        // Phase 17 group A (docs/SUBSCRIPTION_MANAGEMENT.md).
        'trial_extended' => [
            'title' => 'Free trial extended',
            'body' => 'Your free trial now runs until :date.',
        ],
        'plan_invitation' => [
            'title' => 'A plan is available for you: :plan',
            'body' => 'You have been invited to the ":plan" plan. Open Subscription to see it.',
        ],
        'cancel_requested' => [
            'title' => 'Subscription will not renew',
            'body' => 'You keep full access until :date. You can undo this under Subscription before then.',
        ],
        'suspended' => [
            'title' => 'Subscription suspended',
            'body' => 'Your subscription has been suspended. You can still view and export your data. Contact support for help.',
        ],
        'unsuspended' => [
            'title' => 'Subscription restored',
            'body' => 'Your subscription has been restored. Open Subscription to see your access.',
        ],
        'free_launch_ending' => [
            'title' => 'Free launch ends on :date',
            'body' => 'Free access ends in :days day(s), on :date. Nothing is charged automatically: choose a plan under Subscription to keep full access.',
        ],
        'free_launch_ended' => [
            'title' => 'Free launch has ended',
            'body' => 'Free launch access has ended. Your data is safe. Choose a plan under Subscription to keep full access; nothing is charged automatically.',
        ],
        // Phase 17 group B: renewal reminders (D11) and refunds.
        'expires_today' => [
            'title' => 'Your subscription ends today',
            'body' => 'Your subscription ends today. Renew under Subscription to keep full access; nothing is charged automatically.',
        ],
        'expired_reminder' => [
            'title' => 'Your subscription has ended',
            'body' => 'Your subscription ended :days day(s) ago, on :date. Your data is safe. Renew under Subscription to get full access back.',
        ],
        'refund_succeeded' => [
            'title' => 'Refund completed',
            'body' => 'A refund of :amount for payment :reference has been completed. The credit note is under Subscription.',
        ],
    ],
    // Court tracker (Phase 12): the live court room board says your matter is coming up.
    'court' => [
        'case_approaching' => [
            'title' => 'Your matter is coming up: :case',
            'body' => ':courtroom, :court is at item :current. Your matter ":case" is item :item (:ahead ahead). Reported by an advocate in the court room, not by the court.',
        ],
        'case_called' => [
            'title' => 'Your matter is being heard: :case',
            'body' => ':courtroom, :court is reported at item :item, your matter ":case". Reported by an advocate in the court room, not by the court.',
        ],
    ],
    // Advocate network and case referrals (Phase 13).
    'network' => [
        'connection_request' => [
            'title' => 'Connection request from :name',
            'body' => ':name would like to connect with you on the advocate network.',
        ],
        'connection_accepted' => [
            'title' => ':name accepted your request',
            'body' => 'You are now connected with :name.',
        ],
        'referral_received' => [
            'title' => 'New case referral from :name',
            'body' => ':name referred a matter to you: ":title" (:reference). Open it to accept or decline.',
        ],
        'referral_accepted' => [
            'title' => 'Referral accepted: :title',
            'body' => ':name accepted your referral :reference.',
        ],
        'referral_rejected' => [
            'title' => 'Referral declined: :title',
            'body' => ':name declined your referral :reference.',
        ],
        'referral_withdrawn' => [
            'title' => 'Referral withdrawn: :title',
            'body' => ':name withdrew the referral :reference.',
        ],
        'referral_completed' => [
            'title' => 'Referral completed: :title',
            'body' => ':name marked the referral :reference as completed.',
        ],
    ],

    // Client fees (Phase 13). :amount is already formatted with its currency.
    'fees' => [
        'invoice_issued' => [
            'title' => 'New invoice :number from :practice',
            'body' => ':title — :amount is due. Due date: :due_date.',
        ],
        'payment_received' => [
            'title' => 'Payment received: :amount',
            'body' => ':practice recorded your payment of :amount. Receipt :receipt.',
        ],
        'reminder_due' => [
            'title' => 'Fee reminder: invoice :number',
            'body' => ':amount is due to :practice for ":title". Due date: :due_date.',
        ],
        'reminder_overdue' => [
            'title' => 'Payment overdue: invoice :number',
            'body' => ':amount to :practice for ":title" was due on :due_date.',
        ],
        'overdue_advocate' => [
            'title' => 'Invoice :number is overdue',
            'body' => ':client owes :amount. The invoice was due on :due_date.',
        ],
    ],
    'messages' => [
        // Push previews never contain the message text or the case title.
        'new_direct' => ['title' => ':name', 'body' => 'Sent you a new message.'],
        'new_case' => ['title' => ':name', 'body' => 'New message in a case conversation.'],
        'new_group' => ['title' => ':group', 'body' => 'New message from :name.'],
    ],
    'community' => [
        'comment' => ['title' => 'New comment on your post', 'body' => ':name commented on ":title".'],
        'reply' => ['title' => 'New reply to your comment', 'body' => ':name replied to your comment on ":title".'],
        'answer_accepted' => ['title' => 'Your answer was accepted', 'body' => 'Your answer to ":title" was marked as the accepted answer.'],
        'follow' => ['title' => 'New follower', 'body' => ':name started following you in the community.'],
        'group_invitation' => ['title' => 'Group invitation', 'body' => ':name invited you to join the group ":group".'],
        'group_join_request' => ['title' => 'Request to join :group', 'body' => ':name asked to join the group ":group".'],
        'group_request_approved' => ['title' => 'You joined :group', 'body' => 'Your request to join ":group" was approved.'],
    ],
    'moderation' => [
        'content_removed' => ['title' => 'Your post was removed', 'body' => 'Your post ":title" was removed because it does not follow the community guidelines.'],
        'comment_removed' => ['title' => 'Your comment was removed', 'body' => 'Your comment on ":title" was removed because it does not follow the community guidelines.'],
        'warning' => ['title' => 'Warning from the moderators', 'body' => ':reason'],
        'restricted_community' => ['title' => 'Community access restricted', 'body' => 'You cannot post or comment in the community until :until. You can still read posts.'],
        'restricted_messaging' => ['title' => 'Messaging restricted', 'body' => 'You cannot send messages until :until. You can still read your conversations.'],
    ],
    'admin' => [
        'invited' => ['title' => 'Invitation to the admin console', 'body' => ':name invited you to help run the platform. Open the website to accept or decline.'],
        'invitation_accepted' => ['title' => 'Admin invitation accepted', 'body' => ':name accepted your invitation to the admin console.'],
        'invitation_rejected' => ['title' => 'Admin invitation declined', 'body' => ':name declined your invitation to the admin console.'],
        'access_active' => ['title' => 'Admin access restored', 'body' => 'Your access to the admin console is active again.'],
        'access_suspended' => ['title' => 'Admin access suspended', 'body' => 'Your access to the admin console is suspended. Your own account is not affected.'],
        'access_revoked' => ['title' => 'Admin access removed', 'body' => 'Your access to the admin console was removed. Your own account is not affected.'],
    ],
    'verification' => [
        // Phase 16 group A
        'approved' => ['title' => 'Enrollment verified', 'body' => 'The platform team checked your enrollment details. Your profile now shows the verified badge.'],
        'rejected' => ['title' => 'Verification not approved', 'body' => 'Your verification request was not approved. Open your verification page to see why and to apply again.'],
        'info_requested' => ['title' => 'More documents needed', 'body' => 'The platform team needs more documents to verify your enrollment. Open your verification page to add them.'],
        'reverification_required' => ['title' => 'Please verify again', 'body' => 'Your enrollment needs to be verified again. Open your verification page to see why and to send a new request.'],
    ],
    'account_status' => [
        // Phase 16 group A
        'suspended' => ['title' => 'Account suspended', 'body' => 'Your account has been suspended by the platform team. Contact support if you think this is a mistake.'],
        'restored' => ['title' => 'Account restored', 'body' => 'Your account is active again. You can sign in as usual.'],
        'sessions_revoked' => ['title' => 'Signed out everywhere', 'body' => 'The platform team signed your account out on all devices. Sign in again to continue.'],
    ],
    'deletion' => [
        // Phase 16 group A
        'approved' => ['title' => 'Account deletion request approved', 'body' => 'Your account has been deactivated as you asked. Contact support if you need anything about your data.'],
        'declined' => ['title' => 'Account deletion request declined', 'body' => 'Your account deletion request was declined. Open your account settings to see the reply.'],
    ],
    'features' => [
        // Phase 16 group B
    ],
    'complimentary' => [
        // Phase 16 group B
    ],
    'ai_usage' => [
        // Phase 16 group B
        'extra_day' => [
            'title' => 'More AI assistant use today',
            'body' => 'The platform team raised your AI assistant limit for today.',
        ],
        'extra_month' => [
            'title' => 'More AI assistant use this month',
            'body' => 'The platform team raised your AI assistant limit for this month.',
        ],
    ],
    'announcements' => [
        // Phase 16 group C
        'published' => ['title' => 'New announcement', 'body' => 'The platform team has posted an announcement. Open it to read.'],
        'published_critical' => ['title' => 'Important announcement', 'body' => 'The platform team has posted an important announcement. Please read it.'],
    ],
    'support' => [
        // Phase 16 group C
        'replied' => ['title' => 'Reply to your support ticket', 'body' => 'Support replied to ticket :number.'],
        'assigned' => ['title' => 'Support ticket assigned to you', 'body' => 'Ticket :number is now assigned to you.'],
        'status_open' => ['title' => 'Support ticket reopened', 'body' => 'Ticket :number has been reopened.'],
        'status_in_progress' => ['title' => 'Support ticket in progress', 'body' => 'Support is working on ticket :number.'],
        'status_waiting_for_user' => ['title' => 'Support needs your reply', 'body' => 'Ticket :number is waiting for your reply.'],
        'status_resolved' => ['title' => 'Support ticket resolved', 'body' => 'Ticket :number has been resolved. You can rate the help you received.'],
        'status_closed' => ['title' => 'Support ticket closed', 'body' => 'Ticket :number has been closed.'],
    ],
    'feedback' => [
        // Phase 16 group C
        'responded' => ['title' => 'Response to your feedback', 'body' => 'The team responded to ":title".'],
        'status_new' => ['title' => 'Feedback updated', 'body' => '":title" is marked as new.'],
        'status_under_review' => ['title' => 'Feedback under review', 'body' => '":title" is under review.'],
        'status_planned' => ['title' => 'Feedback planned', 'body' => '":title" is planned.'],
        'status_in_development' => ['title' => 'Feedback in development', 'body' => '":title" is in development.'],
        'status_completed' => ['title' => 'Feedback completed', 'body' => '":title" is completed.'],
        'status_rejected' => ['title' => 'Feedback not planned', 'body' => '":title" is not planned for now.'],
    ],
    'appeals' => [
        // Phase 16 group D
        'upheld' => ['title' => 'Your appeal was reviewed', 'body' => 'A moderator reviewed your appeal and kept the original decision. You can see the reason in your appeals.'],
        'overturned' => ['title' => 'Your appeal was accepted', 'body' => 'A moderator accepted your appeal and reversed the decision.'],
    ],
    'legal_library' => [
        // Phase 16 group D
        'published' => ['title' => 'Library entry published', 'body' => '":title" was approved and published in the legal library.'],
        'drafts_waiting' => ['title' => 'Library drafts to review', 'body' => ':count new legal library entries are waiting for approval.'],
    ],
    'referrals' => [
        // Phase 17 group C (platform referral rewards, docs/REFERRAL_AND_REWARDS.md)
        'reward_extra_days' => ['title' => 'Referral reward added', 'body' => ':count extra days were added to your subscription.'],
        'reward_extra_ai' => ['title' => 'Referral reward added', 'body' => ':count extra AI requests were added for this month.'],
        'reward_feature_access' => ['title' => 'Referral reward added', 'body' => 'A feature was switched on for your account for :count days.'],
        'reward_discount_coupon' => ['title' => 'Referral reward added', 'body' => 'A discount coupon was added to your account for your next subscription payment.'],
    ],
    'business_reports' => [
        // Phase 17 group D2: a scheduled business report is ready (Super Admin console).
        'ready' => ['title' => 'Business report ready', 'body' => 'The report ":name" for :from to :to is ready in the admin console.'],
    ],
    // Phase 19 group B2: system operations, sent to console admins with system.view (codes only in the params).
    'system_health_alert' => ['title' => 'System health: :check is :status', 'body' => 'The ":check" health check is now :status (:code). Open System health in the console.'],
    'system_health_recovered' => ['title' => 'System health: :check recovered', 'body' => 'The ":check" health check is back to normal.'],
    'system_error_alert' => ['title' => 'Error to review (:source)', 'body' => 'An error from :source needs a look (:kind, :count occurrences so far). Open Errors in the console.'],
    'system_backup_failed' => ['title' => 'Backup failed', 'body' => 'A backup failed with the code ":code". Open Backups in the console.'],
];
