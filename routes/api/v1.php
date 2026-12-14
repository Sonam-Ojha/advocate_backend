<?php

use App\Enums\Permission;
use App\Http\Controllers\Api\V1\Account\EmailVerificationController;
use App\Http\Controllers\Api\V1\Account\NotificationController;
use App\Http\Controllers\Api\V1\Account\NotificationSettingsController;
use App\Http\Controllers\Api\V1\Account\PreferencesController;
use App\Http\Controllers\Api\V1\Account\ProfileController;
use App\Http\Controllers\Api\V1\Admin\AiProviderController;
use App\Http\Controllers\Api\V1\Admin\AiSettingsController;
use App\Http\Controllers\Api\V1\Admin\AiUsageController;
use App\Http\Controllers\Api\V1\Admin\BillingAdminController;
use App\Http\Controllers\Api\V1\Admin\BillingPlanController;
use App\Http\Controllers\Api\V1\Admin\BillingSubscriberController;
use App\Http\Controllers\Api\V1\Admin\CourtAdminController;
use App\Http\Controllers\Api\V1\Admin\CourtProviderController;
use App\Http\Controllers\Api\V1\Admin\LegalLibraryAdminController;
use App\Http\Controllers\Api\V1\Admin\ModerationController;
use App\Http\Controllers\Api\V1\Ai\AiAssistantController;
use App\Http\Controllers\Api\V1\Ai\AiConversationController;
use App\Http\Controllers\Api\V1\Ai\LegalLibraryController;
use App\Http\Controllers\Api\V1\Auth\LoginController;
use App\Http\Controllers\Api\V1\Auth\OtpController;
use App\Http\Controllers\Api\V1\Auth\PasswordResetController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\SessionController;
use App\Http\Controllers\Api\V1\Billing\BillingController;
use App\Http\Controllers\Api\V1\Billing\WebhookController;
use App\Http\Controllers\Api\V1\Chambers\AssignmentController;
use App\Http\Controllers\Api\V1\Chambers\ChamberController;
use App\Http\Controllers\Api\V1\Chambers\ChamberInvitationController;
use App\Http\Controllers\Api\V1\Chambers\ChamberMemberController;
use App\Http\Controllers\Api\V1\Chambers\ChamberRoleController;
use App\Http\Controllers\Api\V1\Chambers\MyChamberInvitationController;
use App\Http\Controllers\Api\V1\Chambers\PracticeController;
use App\Http\Controllers\Api\V1\Chat\ChatSettingsController;
use App\Http\Controllers\Api\V1\Chat\ConversationController;
use App\Http\Controllers\Api\V1\Chat\GroupController;
use App\Http\Controllers\Api\V1\Chat\MessageController;
use App\Http\Controllers\Api\V1\ClientPortal\InvitationController;
use App\Http\Controllers\Api\V1\ClientPortal\MyCaseController;
use App\Http\Controllers\Api\V1\ClientPortal\MyDocumentController;
use App\Http\Controllers\Api\V1\ClientPortal\MyHearingController;
use App\Http\Controllers\Api\V1\Community\CommunityController;
use App\Http\Controllers\Api\V1\Courts\CaseCourtController;
use App\Http\Controllers\Api\V1\Courts\CauseListController;
use App\Http\Controllers\Api\V1\Courts\CourtBoardController;
use App\Http\Controllers\Api\V1\Courts\CourtDirectoryController;
use App\Http\Controllers\Api\V1\Dashboard\DashboardController;
use App\Http\Controllers\Api\V1\Documents\DocumentController;
use App\Http\Controllers\Api\V1\Documents\DocumentFolderController;
use App\Http\Controllers\Api\V1\Documents\DocumentMetaController;
use App\Http\Controllers\Api\V1\Documents\DocumentVersionController;
use App\Http\Controllers\Api\V1\Finance\EntryController;
use App\Http\Controllers\Api\V1\Finance\FeeController;
use App\Http\Controllers\Api\V1\Finance\MyFeeController;
use App\Http\Controllers\Api\V1\Finance\PaymentController as ClientPaymentController;
use App\Http\Controllers\Api\V1\Finance\ReportController as FinanceReportController;
use App\Http\Controllers\Api\V1\Hearings\HearingController;
use App\Http\Controllers\Api\V1\Hearings\ReminderSettingsController;
use App\Http\Controllers\Api\V1\Network\ConnectionController;
use App\Http\Controllers\Api\V1\Network\DirectoryController;
use App\Http\Controllers\Api\V1\Network\ProfileController as NetworkProfileController;
use App\Http\Controllers\Api\V1\Network\ReferralController;
use App\Http\Controllers\Api\V1\Practice\CaseController;
use App\Http\Controllers\Api\V1\Practice\CaseNoteController;
use App\Http\Controllers\Api\V1\Practice\CaseTimelineController;
use App\Http\Controllers\Api\V1\Practice\ClientController;
use App\Http\Controllers\Api\V1\Practice\ClientInvitationController;
use App\Http\Controllers\Api\V1\Search\SearchController;
use App\Http\Controllers\Api\V1\System\ConfigController;
use App\Http\Controllers\Api\V1\System\HealthController;
use App\Http\Controllers\Api\V1\Tasks\TaskController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1 — /api/v1/*
|--------------------------------------------------------------------------
|
| Route names are prefixed with "api.v1.".
| Web SPA: call GET /sanctum/csrf-cookie first, then use the session cookie.
| Mobile: send "Authorization: Bearer <token>" from the login response.
|
*/

Route::get('health', HealthController::class)->name('health');
Route::get('config', ConfigController::class)->name('config');

// ── Authentication (guests) ───────────────────────────────────────────────
Route::prefix('auth')->name('auth.')->group(function () {
    Route::middleware('auth.method:email')->group(function () {
        Route::post('register/email', [RegisterController::class, 'email'])
            ->middleware('throttle:auth-register')->name('register.email');
        Route::post('login', [LoginController::class, 'login'])
            ->middleware('throttle:auth-login')->name('login');
        Route::post('password/forgot', [PasswordResetController::class, 'forgot'])
            ->middleware('throttle:auth-password')->name('password.forgot');
        Route::post('password/reset', [PasswordResetController::class, 'reset'])
            ->middleware('throttle:auth-password')->name('password.reset');
    });

    Route::middleware('auth.method:otp')->group(function () {
        Route::post('otp/send', [OtpController::class, 'send'])
            ->middleware('throttle:auth-otp')->name('otp.send');
        Route::post('otp/login', [OtpController::class, 'login'])
            ->middleware('throttle:auth-otp')->name('otp.login');
        Route::post('register/mobile', [RegisterController::class, 'mobile'])
            ->middleware('throttle:auth-register')->name('register.mobile');
    });

    // Super Admin: email + password, web session only, stricter limit.
    Route::post('admin/login', [LoginController::class, 'admin'])
        ->middleware('throttle:auth-admin')->name('admin.login');
});

// Client portal invitation link lookup (public: the invitee may not have an account yet).
Route::get('invitations/{token}', [InvitationController::class, 'show'])
    ->middleware('throttle:invitations')->name('invitations.show');

// Payment gateway webhooks (Phase 11): public, trusted only after the signature check.
Route::post('billing/webhooks/{gateway}', WebhookController::class)
    ->where('gateway', '[a-z]+')->middleware('throttle:billing-webhooks')->name('billing.webhooks');

// ── Authenticated ─────────────────────────────────────────────────────────
// Phase 16: public CMS pages (read-only, published only).
require __DIR__.'/public-content.php';
require __DIR__.'/public-system.php';

Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('auth/me', [SessionController::class, 'me'])->name('auth.me');
    Route::post('auth/logout', [SessionController::class, 'logout'])->name('auth.logout');
    Route::post('auth/logout-all', [SessionController::class, 'logoutAll'])->name('auth.logout-all');

    Route::prefix('account')->name('account.')->group(function () {
        Route::patch('profile', [ProfileController::class, 'update'])->name('profile.update');
        Route::put('password', [ProfileController::class, 'password'])
            ->middleware('throttle:auth-password')->name('password.update');
        Route::patch('advocate-profile', [ProfileController::class, 'advocate'])
            ->middleware('permission:'.Permission::AccessAdvocatePortal->value)->name('advocate-profile.update');
        Route::get('devices', [ProfileController::class, 'devices'])->name('devices.index');
        Route::delete('devices/{id}', [ProfileController::class, 'revokeDevice'])
            ->whereNumber('id')->name('devices.destroy');

        Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
        Route::post('notifications/{id}/read', [NotificationController::class, 'read'])
            ->whereUuid('id')->name('notifications.read');

        // Phase 07: channel choices, delivery history, device push tokens.
        Route::get('notification-preferences', [NotificationSettingsController::class, 'preferences'])->name('notification-preferences.show');
        Route::put('notification-preferences', [NotificationSettingsController::class, 'updatePreferences'])->name('notification-preferences.update');
        Route::get('notification-deliveries', [NotificationSettingsController::class, 'deliveries'])->name('notification-deliveries.index');
        Route::post('push-tokens', [NotificationSettingsController::class, 'storePushToken'])
            ->middleware('throttle:push-tokens')->name('push-tokens.store');
        Route::delete('push-tokens', [NotificationSettingsController::class, 'destroyPushToken'])->name('push-tokens.destroy');

        // Phase 09: email ownership (one-time code).
        Route::post('email/verification', [EmailVerificationController::class, 'send'])
            ->middleware('throttle:email-verification')->name('email.verification.send');
        Route::post('email/verify', [EmailVerificationController::class, 'verify'])
            ->middleware('throttle:email-verify')->name('email.verify');

        // Phase 15: theme, text size, dashboard layout, quick actions and onboarding (every role, own account only).
        Route::get('preferences', [PreferencesController::class, 'show'])->name('preferences.show');
        Route::patch('preferences', [PreferencesController::class, 'update'])->name('preferences.update');
        Route::post('preferences/reset', [PreferencesController::class, 'reset'])->name('preferences.reset');
        Route::patch('onboarding', [PreferencesController::class, 'onboarding'])->name('onboarding.update');
    });

    // Phase 15: universal search over the modules the person can already open (App\Services\Search\UniversalSearch).
    // A read, so subscription read-only mode does not affect it. The Super Admin gets no results.
    Route::get('search', SearchController::class)->middleware('throttle:search')->name('search');

    // Role dashboards (Phase 04).
    Route::prefix('dashboard')->name('dashboard.')->group(function () {
        Route::get('advocate', [DashboardController::class, 'advocate'])
            ->middleware('permission:'.Permission::AccessAdvocatePortal->value)->name('advocate');
        Route::get('client', [DashboardController::class, 'client'])
            ->middleware('permission:'.Permission::AccessClientPortal->value)->name('client');
    });

    // ── Client and case management (Phase 05) — advocates ────────────────
    // Scope (organization + responsible advocate) is enforced by
    // App\Services\Practice\PracticeAccess in every controller.
    // Phase 11: "subscription" refuses writes in read-only mode and gates premium features and plan limits.
    Route::middleware(['permission:'.Permission::AccessAdvocatePortal->value, 'subscription'])->group(function () {
        Route::get('clients', [ClientController::class, 'index'])->name('clients.index');
        Route::post('clients', [ClientController::class, 'store'])->name('clients.store');
        Route::get('clients/{client}', [ClientController::class, 'show'])->whereUuid('client')->name('clients.show');
        Route::patch('clients/{client}', [ClientController::class, 'update'])->whereUuid('client')->name('clients.update');
        Route::post('clients/{client}/archive', [ClientController::class, 'archive'])->whereUuid('client')->name('clients.archive');
        Route::post('clients/{client}/restore', [ClientController::class, 'restore'])->whereUuid('client')->name('clients.restore');
        Route::post('clients/{client}/invitation', [ClientInvitationController::class, 'store'])
            ->whereUuid('client')->middleware('throttle:invitations-send')->name('clients.invitation.store');
        Route::delete('clients/{client}/invitation', [ClientInvitationController::class, 'destroy'])
            ->whereUuid('client')->name('clients.invitation.destroy');

        Route::get('cases', [CaseController::class, 'index'])->name('cases.index');
        Route::post('cases', [CaseController::class, 'store'])->name('cases.store');
        Route::get('cases/{case}', [CaseController::class, 'show'])->whereUuid('case')->name('cases.show');
        Route::patch('cases/{case}', [CaseController::class, 'update'])->whereUuid('case')->name('cases.update');
        Route::post('cases/{case}/archive', [CaseController::class, 'archive'])->whereUuid('case')->name('cases.archive');
        Route::post('cases/{case}/restore', [CaseController::class, 'restore'])->whereUuid('case')->name('cases.restore');

        Route::get('cases/{case}/notes', [CaseNoteController::class, 'index'])->whereUuid('case')->name('cases.notes.index');
        Route::post('cases/{case}/notes', [CaseNoteController::class, 'store'])->whereUuid('case')->name('cases.notes.store');
        Route::patch('cases/{case}/notes/{note}', [CaseNoteController::class, 'update'])
            ->whereUuid(['case', 'note'])->name('cases.notes.update');
        Route::delete('cases/{case}/notes/{note}', [CaseNoteController::class, 'destroy'])
            ->whereUuid(['case', 'note'])->name('cases.notes.destroy');

        Route::get('cases/{case}/timeline', [CaseTimelineController::class, 'index'])->whereUuid('case')->name('cases.timeline.index');
        Route::post('cases/{case}/timeline', [CaseTimelineController::class, 'store'])->whereUuid('case')->name('cases.timeline.store');

        // ── Documents (Phase 06) — scope enforced by App\Services\Documents\DocumentAccess ──
        Route::get('documents', [DocumentController::class, 'index'])->name('documents.index');
        Route::get('document-tags', [DocumentMetaController::class, 'tags'])->name('documents.tags');
        Route::post('cases/{case}/documents', [DocumentController::class, 'store'])
            ->whereUuid('case')->middleware('throttle:documents-upload')->name('cases.documents.store');
        Route::post('cases/{case}/documents/scan', [DocumentController::class, 'scan'])
            ->whereUuid('case')->middleware('throttle:documents-upload')->name('cases.documents.scan');
        Route::get('cases/{case}/document-folders', [DocumentFolderController::class, 'index'])->whereUuid('case')->name('cases.document-folders.index');
        Route::post('cases/{case}/document-folders', [DocumentFolderController::class, 'store'])->whereUuid('case')->name('cases.document-folders.store');
        Route::patch('cases/{case}/document-folders/{folder}', [DocumentFolderController::class, 'update'])
            ->whereUuid(['case', 'folder'])->name('cases.document-folders.update');
        Route::delete('cases/{case}/document-folders/{folder}', [DocumentFolderController::class, 'destroy'])
            ->whereUuid(['case', 'folder'])->name('cases.document-folders.destroy');

        Route::prefix('documents/{document}')->whereUuid('document')->name('documents.')->group(function () {
            Route::get('/', [DocumentController::class, 'show'])->name('show');
            Route::patch('/', [DocumentController::class, 'update'])->name('update');
            Route::post('archive', [DocumentController::class, 'archive'])->name('archive');
            Route::post('restore', [DocumentController::class, 'restore'])->name('restore');
            Route::get('download', [DocumentController::class, 'download'])->name('download');
            Route::get('preview', [DocumentController::class, 'preview'])->name('preview');
            Route::get('text', [DocumentController::class, 'text'])->name('text');
            Route::post('text/retry', [DocumentController::class, 'retryText'])->name('text.retry');
            Route::put('shares', [DocumentController::class, 'shares'])->name('shares');
            Route::get('activity', [DocumentMetaController::class, 'activity'])->name('activity');
            Route::get('versions', [DocumentVersionController::class, 'index'])->name('versions.index');
            Route::post('versions', [DocumentVersionController::class, 'store'])
                ->middleware('throttle:documents-upload')->name('versions.store');
            Route::post('versions/{version}/restore', [DocumentVersionController::class, 'restore'])
                ->whereUuid('version')->name('versions.restore');
        });

        // ── Hearings, reminders and tasks (Phase 07) ─────────────────────
        // Hearing scope follows the case (HearingAccess); tasks: TaskAccess.
        Route::get('hearings', [HearingController::class, 'index'])->name('hearings.index');
        Route::get('cases/{case}/hearings', [HearingController::class, 'caseIndex'])->whereUuid('case')->name('cases.hearings.index');
        Route::post('cases/{case}/hearings', [HearingController::class, 'store'])->whereUuid('case')->name('cases.hearings.store');
        Route::get('hearings/{hearing}', [HearingController::class, 'show'])->whereUuid('hearing')->name('hearings.show');
        Route::patch('hearings/{hearing}', [HearingController::class, 'update'])->whereUuid('hearing')->name('hearings.update');
        Route::post('hearings/{hearing}/outcome', [HearingController::class, 'outcome'])->whereUuid('hearing')->name('hearings.outcome');
        Route::get('hearings/{hearing}/reminders', [HearingController::class, 'reminders'])->whereUuid('hearing')->name('hearings.reminders');

        Route::get('reminder-settings', [ReminderSettingsController::class, 'show'])->name('reminder-settings.show');
        Route::put('reminder-settings', [ReminderSettingsController::class, 'update'])->name('reminder-settings.update');
        Route::delete('reminder-settings', [ReminderSettingsController::class, 'destroy'])->name('reminder-settings.destroy');

        Route::get('practice/members', [TaskController::class, 'members'])->name('practice.members');
        Route::get('tasks', [TaskController::class, 'index'])->name('tasks.index');
        Route::post('tasks', [TaskController::class, 'store'])->name('tasks.store');
        Route::get('tasks/{task}', [TaskController::class, 'show'])->whereUuid('task')->name('tasks.show');
        Route::patch('tasks/{task}', [TaskController::class, 'update'])->whereUuid('task')->name('tasks.update');
        Route::post('tasks/{task}/complete', [TaskController::class, 'complete'])->whereUuid('task')->name('tasks.complete');
        Route::post('tasks/{task}/reopen', [TaskController::class, 'reopen'])->whereUuid('task')->name('tasks.reopen');
        Route::delete('tasks/{task}', [TaskController::class, 'destroy'])->whereUuid('task')->name('tasks.destroy');

        // ── Court tracker (Phase 12, contract in docs/COURT_TRACKER.md) ──────
        // Case court records and cause lists follow the case (PracticeAccess);
        // the court directory and the live board are shared by all advocates.
        Route::middleware('court.tracker')->group(function () {
            Route::get('cases/{case}/court', [CaseCourtController::class, 'show'])->whereUuid('case')->name('cases.court.show');
            Route::put('cases/{case}/court', [CaseCourtController::class, 'update'])->whereUuid('case')->name('cases.court.update');
            Route::post('cases/{case}/court/refresh', [CaseCourtController::class, 'refresh'])
                ->whereUuid('case')->middleware('throttle:court-refresh')->name('cases.court.refresh');
            Route::post('cases/{case}/court/entries', [CaseCourtController::class, 'storeEntry'])->whereUuid('case')->name('cases.court.entries.store');
            Route::patch('cases/{case}/court/entries/{entry}', [CaseCourtController::class, 'updateEntry'])
                ->whereUuid(['case', 'entry'])->name('cases.court.entries.update');
            Route::delete('cases/{case}/court/entries/{entry}', [CaseCourtController::class, 'destroyEntry'])
                ->whereUuid(['case', 'entry'])->name('cases.court.entries.destroy');
            Route::post('cases/{case}/cause-list', [CauseListController::class, 'store'])->whereUuid('case')->name('cases.cause-list.store');

            Route::prefix('courts')->name('courts.')->group(function () {
                Route::get('status', [CourtDirectoryController::class, 'status'])->name('status');
                Route::get('/', [CourtDirectoryController::class, 'index'])->name('index');
                Route::post('/', [CourtDirectoryController::class, 'store'])->middleware('throttle:court-directory')->name('store');
                Route::post('{court}/courtrooms', [CourtDirectoryController::class, 'storeCourtroom'])
                    ->whereUuid('court')->middleware('throttle:court-directory')->name('courtrooms.store');

                Route::get('board', [CourtBoardController::class, 'index'])->name('board.index');
                Route::get('board/{courtroom}', [CourtBoardController::class, 'show'])->whereUuid('courtroom')->name('board.show');
                Route::post('board/{courtroom}/updates', [CourtBoardController::class, 'report'])
                    ->whereUuid('courtroom')->middleware('throttle:court-report')->name('board.report');

                Route::get('cause-list', [CauseListController::class, 'index'])->name('cause-list.index');
                Route::patch('cause-list/{item}', [CauseListController::class, 'update'])->whereUuid('item')->name('cause-list.update');
                Route::delete('cause-list/{item}', [CauseListController::class, 'destroy'])->whereUuid('item')->name('cause-list.destroy');
            });
        });

        // ── Chambers and junior advocates (Phase 08, contract in docs/CHAMBERS.md) ──
        // Practice endpoints above follow the X-Practice header (PracticeAccess);
        // chamber endpoints take the chamber in the URL (members only, else 404).
        Route::get('practices', PracticeController::class)->name('practices.index');
        Route::put('cases/{case}/assignment', [AssignmentController::class, 'case'])->whereUuid('case')->name('cases.assignment');
        Route::put('clients/{client}/assignment', [AssignmentController::class, 'client'])->whereUuid('client')->name('clients.assignment');

        Route::get('chamber-invitations', [MyChamberInvitationController::class, 'index'])->name('chamber-invitations.index');
        Route::post('chamber-invitations/{invitation}/accept', [MyChamberInvitationController::class, 'accept'])
            ->whereUuid('invitation')->name('chamber-invitations.accept');
        Route::post('chamber-invitations/{invitation}/reject', [MyChamberInvitationController::class, 'reject'])
            ->whereUuid('invitation')->name('chamber-invitations.reject');

        Route::post('chambers', [ChamberController::class, 'store'])->name('chambers.store');
        Route::prefix('chambers/{chamber}')->whereUuid('chamber')->name('chambers.')->group(function () {
            Route::get('/', [ChamberController::class, 'show'])->name('show');
            Route::patch('/', [ChamberController::class, 'update'])->name('update');
            Route::post('leave', [ChamberController::class, 'leave'])->name('leave');
            Route::get('dashboard', [ChamberController::class, 'dashboard'])->name('dashboard');
            Route::get('audit', [ChamberController::class, 'audit'])->name('audit');

            Route::get('members', [ChamberMemberController::class, 'index'])->name('members.index');
            Route::patch('members/{user}', [ChamberMemberController::class, 'update'])->whereUuid('user')->name('members.update');
            Route::delete('members/{user}', [ChamberMemberController::class, 'destroy'])->whereUuid('user')->name('members.destroy');
            Route::get('members/{user}/activity', [ChamberMemberController::class, 'activity'])->whereUuid('user')->name('members.activity');

            Route::get('roles', [ChamberRoleController::class, 'index'])->name('roles.index');
            Route::put('roles/{role}', [ChamberRoleController::class, 'update'])->where('role', '[a-z_]+')->name('roles.update');
            Route::delete('roles/{role}', [ChamberRoleController::class, 'destroy'])->where('role', '[a-z_]+')->name('roles.destroy');

            Route::get('invitations', [ChamberInvitationController::class, 'index'])->name('invitations.index');
            Route::post('invitations', [ChamberInvitationController::class, 'store'])
                ->middleware('throttle:chamber-invitations')->name('invitations.store');
            Route::delete('invitations/{invitation}', [ChamberInvitationController::class, 'destroy'])
                ->whereUuid('invitation')->name('invitations.destroy');
        });

        // ── Advocate network and case referrals (Phase 13, contract in docs/NETWORK_AND_FINANCE.md) ──
        // Account-level data (no practice): a profile is seen only when it is listed or the two
        // advocates already have a connection or a referral (NetworkProfiles), and a referral only by
        // its two parties (Referrals). Sending a referral from a case needs that case's permissions.
        Route::middleware('feature:network')->group(function () {
            Route::prefix('network')->name('network.')->group(function () {
                Route::get('/', [DirectoryController::class, 'overview'])->name('overview');
                Route::get('profile', [NetworkProfileController::class, 'show'])->name('profile.show');
                Route::patch('profile', [NetworkProfileController::class, 'update'])->name('profile.update');
                Route::post('profile/photo', [NetworkProfileController::class, 'storePhoto'])
                    ->middleware('throttle:network-write')->name('profile.photo.store');
                Route::delete('profile/photo', [NetworkProfileController::class, 'destroyPhoto'])->name('profile.photo.destroy');

                Route::get('advocates', [DirectoryController::class, 'index'])->middleware('throttle:network-search')->name('advocates.index');
                Route::get('advocates/{advocate}', [DirectoryController::class, 'show'])->whereUuid('advocate')->name('advocates.show');
                Route::get('advocates/{advocate}/photo', [DirectoryController::class, 'photo'])->whereUuid('advocate')->name('advocates.photo');

                Route::get('connections', [ConnectionController::class, 'index'])->name('connections.index');
                Route::post('connections', [ConnectionController::class, 'store'])->middleware('throttle:network-write')->name('connections.store');
                Route::post('connections/{connection}/accept', [ConnectionController::class, 'accept'])
                    ->whereUuid('connection')->name('connections.accept');
                Route::post('connections/{connection}/reject', [ConnectionController::class, 'reject'])
                    ->whereUuid('connection')->name('connections.reject');
                Route::delete('connections/{connection}', [ConnectionController::class, 'destroy'])
                    ->whereUuid('connection')->name('connections.destroy');
            });

            Route::get('referrals', [ReferralController::class, 'index'])->name('referrals.index');
            Route::post('referrals', [ReferralController::class, 'store'])->middleware('throttle:network-write')->name('referrals.store');
            Route::prefix('referrals/{referral}')->whereUuid('referral')->name('referrals.')->group(function () {
                Route::get('/', [ReferralController::class, 'show'])->name('show');
                Route::post('accept', [ReferralController::class, 'accept'])->name('accept');
                Route::post('reject', [ReferralController::class, 'reject'])->name('reject');
                Route::post('withdraw', [ReferralController::class, 'withdraw'])->name('withdraw');
                Route::post('complete', [ReferralController::class, 'complete'])->name('complete');
                Route::post('files', [ReferralController::class, 'storeFile'])->middleware('throttle:network-write')->name('files.store');
                Route::delete('files/{file}', [ReferralController::class, 'destroyFile'])->whereUuid('file')->name('files.destroy');
                Route::get('files/{file}', [ReferralController::class, 'file'])->whereUuid('file')->name('files.show');
            });
        });

        // ── Client fees, income and expenses (Phase 13, contract in docs/NETWORK_AND_FINANCE.md) ──
        // Practice data: the practice comes from X-Practice (PracticeAccess); reading needs
        // `finances.view`, changing `finances.manage` (FinanceAccess). Out of scope = 404.
        Route::middleware('feature:billing')->prefix('finance')->name('finance.')->group(function () {
            Route::get('dashboard', [FinanceReportController::class, 'dashboard'])->name('dashboard');
            Route::get('report', [FinanceReportController::class, 'report'])->name('report');
            Route::get('outstanding', [FinanceReportController::class, 'outstanding'])->name('outstanding');
            Route::get('export', [FinanceReportController::class, 'export'])->middleware('throttle:finance-export')->name('export');
            Route::get('audit', [FinanceReportController::class, 'audit'])->name('audit');
            Route::get('settings', [FinanceReportController::class, 'settings'])->name('settings.show');
            Route::put('settings', [FinanceReportController::class, 'updateSettings'])->name('settings.update');

            Route::get('fees', [FeeController::class, 'index'])->name('fees.index');
            Route::post('fees', [FeeController::class, 'store'])->name('fees.store');
            Route::prefix('fees/{fee}')->whereUuid('fee')->name('fees.')->group(function () {
                Route::get('/', [FeeController::class, 'show'])->name('show');
                Route::patch('/', [FeeController::class, 'update'])->name('update');
                Route::delete('/', [FeeController::class, 'destroy'])->name('destroy');
                Route::post('issue', [FeeController::class, 'issue'])->name('issue');
                Route::post('cancel', [FeeController::class, 'cancel'])->name('cancel');
                Route::post('apply-advance', [FeeController::class, 'applyAdvance'])->name('apply-advance');
                Route::post('remind', [FeeController::class, 'remind'])->middleware('throttle:finance-remind')->name('remind');
                Route::get('pdf', [FeeController::class, 'pdf'])->name('pdf');
            });

            Route::get('payments', [ClientPaymentController::class, 'index'])->name('payments.index');
            Route::post('payments', [ClientPaymentController::class, 'store'])->name('payments.store');
            Route::get('payments/{payment}', [ClientPaymentController::class, 'show'])->whereUuid('payment')->name('payments.show');
            Route::post('payments/{payment}/void', [ClientPaymentController::class, 'void'])->whereUuid('payment')->name('payments.void');
            Route::get('payments/{payment}/receipt', [ClientPaymentController::class, 'receipt'])->whereUuid('payment')->name('payments.receipt');

            Route::get('categories', [EntryController::class, 'categories'])->name('categories.index');
            Route::post('categories', [EntryController::class, 'storeCategory'])->name('categories.store');
            Route::delete('categories/{category}', [EntryController::class, 'destroyCategory'])->whereUuid('category')->name('categories.destroy');

            Route::get('entries', [EntryController::class, 'index'])->name('entries.index');
            Route::post('entries', [EntryController::class, 'store'])->name('entries.store');
            Route::prefix('entries/{entry}')->whereUuid('entry')->name('entries.')->group(function () {
                Route::get('/', [EntryController::class, 'show'])->name('show');
                Route::patch('/', [EntryController::class, 'update'])->name('update');
                Route::delete('/', [EntryController::class, 'destroy'])->name('destroy');
                Route::post('files', [EntryController::class, 'storeFile'])->name('files.store');
                Route::delete('files/{file}', [EntryController::class, 'destroyFile'])->whereUuid('file')->name('files.destroy');
                Route::get('files/{file}', [EntryController::class, 'file'])->whereUuid('file')->name('files.show');
            });
        });
    });

    // ── AI assistant (Phase 09, docs/AI_INTEGRATION.md) ──────────────────
    // Personal conversations; no case or document data is sent to providers.
    Route::middleware(['permission:'.Permission::UseAiAssistant->value, 'subscription'])->prefix('ai')->name('ai.')->group(function () {
        Route::get('status', [AiAssistantController::class, 'status'])->name('status');
        Route::post('consent', [AiAssistantController::class, 'consent'])->name('consent.store');
        Route::delete('consent', [AiAssistantController::class, 'withdraw'])->name('consent.destroy');
        Route::get('conversations', [AiConversationController::class, 'index'])->name('conversations.index');
        Route::post('conversations', [AiConversationController::class, 'store'])
            ->middleware('throttle:ai-chat')->name('conversations.store');
        Route::get('conversations/{conversation}', [AiConversationController::class, 'show'])
            ->whereUuid('conversation')->name('conversations.show');
        Route::patch('conversations/{conversation}', [AiConversationController::class, 'update'])
            ->whereUuid('conversation')->name('conversations.update');
        Route::delete('conversations/{conversation}', [AiConversationController::class, 'destroy'])
            ->whereUuid('conversation')->name('conversations.destroy');
        Route::post('conversations/{conversation}/messages', [AiConversationController::class, 'message'])
            ->whereUuid('conversation')->middleware('throttle:ai-chat')->name('conversations.messages.store');
        Route::get('library', [LegalLibraryController::class, 'index'])->name('library.index');
        Route::get('library/{source}', [LegalLibraryController::class, 'show'])->whereUuid('source')->name('library.show');
    });

    // ── Super Admin: court data providers, directory, board reporters (Phase 12) ──
    // Counts and account-level data only: never a case or anything from a practice.
    Route::middleware(['admin:courts', 'throttle:admin-api'])->prefix('admin/courts')->name('admin.courts.')->group(function () {
        Route::get('overview', [CourtAdminController::class, 'overview'])->name('overview');
        Route::get('providers', [CourtProviderController::class, 'index'])->name('providers.index');
        Route::patch('providers/{provider}', [CourtProviderController::class, 'update'])
            ->where('provider', '[a-z_]+')->middleware('admin.reauth')->name('providers.update');
        Route::post('providers/{provider}/test', [CourtProviderController::class, 'test'])
            ->where('provider', '[a-z_]+')->middleware('throttle:court-test')->name('providers.test');
        Route::get('settings', [CourtAdminController::class, 'settings'])->name('settings.show');
        Route::patch('settings', [CourtAdminController::class, 'updateSettings'])->name('settings.update');
        Route::get('directory', [CourtAdminController::class, 'courts'])->name('directory.index');
        Route::post('directory', [CourtAdminController::class, 'storeCourt'])->middleware('admin:courts.create')->name('directory.store');
        Route::patch('directory/{court}', [CourtAdminController::class, 'updateCourt'])->whereUuid('court')->name('directory.update');
        Route::post('directory/{court}/courtrooms', [CourtAdminController::class, 'storeCourtroom'])->whereUuid('court')->middleware('admin:courts.create')->name('courtrooms.store');
        Route::patch('courtrooms/{courtroom}', [CourtAdminController::class, 'updateCourtroom'])->whereUuid('courtroom')->name('courtrooms.update');
        Route::get('reporters', [CourtAdminController::class, 'reporters'])->name('reporters.index');
        Route::put('reporters/{user}', [CourtAdminController::class, 'decideReporter'])->whereUuid('user')->name('reporters.decide');
        Route::delete('reporters/{user}', [CourtAdminController::class, 'clearReporter'])->whereUuid('user')->name('reporters.clear');
        Route::get('updates', [CourtAdminController::class, 'updates'])->name('updates.index');
        Route::delete('updates/{update}', [CourtAdminController::class, 'destroyUpdate'])->whereUuid('update')->name('updates.destroy');
    });

    // ── Super Admin: AI providers, settings and usage (Phase 09) ─────────
    Route::middleware(['admin:ai', 'throttle:admin-api'])->prefix('admin/ai')->name('admin.ai.')->group(function () {
        Route::get('providers', [AiProviderController::class, 'index'])->name('providers.index');
        Route::patch('providers/{provider}', [AiProviderController::class, 'update'])
            ->where('provider', '[a-z]+')->middleware('admin.reauth')->name('providers.update');
        Route::post('providers/{provider}/test', [AiProviderController::class, 'test'])
            ->where('provider', '[a-z]+')->middleware('throttle:ai-test')->name('providers.test');
        Route::get('settings', [AiSettingsController::class, 'show'])->name('settings.show');
        Route::put('settings', [AiSettingsController::class, 'update'])->middleware('admin.reauth')->name('settings.update');
        Route::get('usage', [AiUsageController::class, 'summary'])->name('usage.summary');
        Route::get('usage/users', [AiUsageController::class, 'users'])->name('usage.users');
        Route::put('users/{user}/limits', [AiUsageController::class, 'updateLimits'])
            ->whereUuid('user')->name('users.limits.update');
    });

    // ── Super Admin: legal knowledge base (Phase 10; Phase 16: legal.* permissions) ──
    Route::middleware(['admin:legal', 'throttle:admin-api'])->prefix('admin/ai')->name('admin.ai.')->group(function () {
        Route::get('library', [LegalLibraryAdminController::class, 'index'])->name('library.index');
        Route::post('library', [LegalLibraryAdminController::class, 'store'])->middleware('admin:legal.create')->name('library.store');
        Route::get('library/overview', [LegalLibraryAdminController::class, 'overview'])->name('library.overview');
        Route::post('library/catalogue', [LegalLibraryAdminController::class, 'catalogue'])->name('library.catalogue');
        Route::get('library/import-options', [LegalLibraryAdminController::class, 'importOptions'])->name('library.import-options');
        Route::get('library/import-options/benches', [LegalLibraryAdminController::class, 'benches'])->name('library.benches');
        Route::get('library/imports', [LegalLibraryAdminController::class, 'runs'])->name('library.imports.index');
        Route::post('library/imports', [LegalLibraryAdminController::class, 'startImport'])->name('library.imports.store');
        Route::get('library/imports/{run}', [LegalLibraryAdminController::class, 'run'])->whereUuid('run')->name('library.imports.show');
        Route::post('library/check-updates', [LegalLibraryAdminController::class, 'checkUpdates'])->name('library.check-updates');
        Route::post('library/reindex', [LegalLibraryAdminController::class, 'reindex'])->name('library.reindex');
        Route::get('library/{source}', [LegalLibraryAdminController::class, 'show'])->whereUuid('source')->name('library.show');
        Route::delete('library/{source}', [LegalLibraryAdminController::class, 'destroy'])->whereUuid('source')->name('library.destroy');
    });

    // ── Subscription and billing (Phase 11, docs/SUBSCRIPTIONS.md) — advocates ──
    // Outside the "subscription" check on purpose: a read-only advocate can see plans, renew and export.
    Route::middleware('permission:'.Permission::AccessAdvocatePortal->value)->prefix('billing')->name('billing.')->group(function () {
        Route::get('plans', [BillingController::class, 'plans'])->name('plans');
        Route::get('subscription', [BillingController::class, 'subscription'])->name('subscription');
        Route::post('checkout', [BillingController::class, 'checkout'])->middleware('throttle:billing-checkout')->name('checkout');
        Route::get('payments', [BillingController::class, 'payments'])->name('payments.index');
        Route::get('payments/{payment}', [BillingController::class, 'payment'])->whereUuid('payment')->name('payments.show');
        Route::post('payments/{payment}/simulate', [BillingController::class, 'simulate'])
            ->whereUuid('payment')->middleware('throttle:billing-checkout')->name('payments.simulate');
        Route::get('invoices', [BillingController::class, 'invoices'])->name('invoices.index');
        Route::get('invoices/{invoice}', [BillingController::class, 'invoice'])->whereUuid('invoice')->name('invoices.show');
        Route::get('invoices/{invoice}/download', [BillingController::class, 'downloadInvoice'])->whereUuid('invoice')->name('invoices.download');
        Route::get('export', [BillingController::class, 'export'])->middleware('throttle:billing-export')->name('export');

        // Phase 17 (docs/PHASE_17_PLAN.md): one file per work group, required inside this advocate billing group.
        require __DIR__.'/billing-subscriptions.php';
        require __DIR__.'/billing-payments.php';
        require __DIR__.'/billing-growth.php';
    });

    // ── Super Admin: plans, subscribers, complimentary access, payments, audit (Phase 11) ──
    Route::middleware(['admin:billing', 'throttle:admin-api'])->prefix('admin/billing')->name('admin.billing.')->group(function () {
        Route::get('overview', [BillingAdminController::class, 'overview'])->name('overview');
        Route::get('settings', [BillingAdminController::class, 'settings'])->name('settings.show');
        Route::put('settings', [BillingAdminController::class, 'updateSettings'])->middleware('admin.reauth')->name('settings.update');
        Route::get('payments', [BillingAdminController::class, 'payments'])->name('payments.index');
        Route::get('audit', [BillingAdminController::class, 'auditLog'])->name('audit.index');

        Route::get('plans', [BillingPlanController::class, 'index'])->name('plans.index');
        Route::post('plans', [BillingPlanController::class, 'store'])->name('plans.store');
        Route::patch('plans/{plan}', [BillingPlanController::class, 'update'])->whereUuid('plan')->name('plans.update');
        Route::post('plans/{plan}/activate', [BillingPlanController::class, 'activate'])->whereUuid('plan')->name('plans.activate');
        Route::post('plans/{plan}/deactivate', [BillingPlanController::class, 'deactivate'])->whereUuid('plan')->name('plans.deactivate');

        Route::get('subscribers', [BillingSubscriberController::class, 'index'])->name('subscribers.index');
        Route::prefix('subscribers/{user}')->whereUuid('user')->name('subscribers.')->group(function () {
            Route::get('/', [BillingSubscriberController::class, 'show'])->name('show');
            Route::post('subscription', [BillingSubscriberController::class, 'activate'])->name('subscription.activate');
            Route::post('subscription/extend', [BillingSubscriberController::class, 'extend'])->name('subscription.extend');
        });
    });

    // ── Super Admin: complimentary access (Phase 11; Phase 16: complimentary.* permissions) ──
    Route::middleware('throttle:admin-api')->prefix('admin/billing/subscribers/{user}')->whereUuid('user')->name('admin.billing.subscribers.')->group(function () {
        Route::post('complimentary', [BillingSubscriberController::class, 'grantComplimentary'])->middleware('admin:complimentary.create')->name('complimentary.grant');
        Route::patch('complimentary', [BillingSubscriberController::class, 'changeComplimentary'])->middleware('admin:complimentary.edit')->name('complimentary.change');
        Route::post('complimentary/{access}/reactivate', [BillingSubscriberController::class, 'reactivateComplimentary'])->middleware('admin:complimentary.create')->name('complimentary.reactivate');
        Route::delete('complimentary', [BillingSubscriberController::class, 'revokeComplimentary'])->middleware(['admin:complimentary.edit', 'admin.reauth'])->name('complimentary.revoke');
    });

    // ── Client portal (Phase 05) — clients ───────────────────────────────
    // Scope (client records linked to this account) is enforced by
    // App\Services\Practice\ClientPortalAccess.
    Route::middleware('permission:'.Permission::AccessClientPortal->value)->group(function () {
        Route::get('my/cases', [MyCaseController::class, 'index'])->name('my.cases.index');
        Route::get('my/cases/{case}', [MyCaseController::class, 'show'])->whereUuid('case')->name('my.cases.show');
        Route::get('my/cases/{case}/hearings', [MyHearingController::class, 'caseIndex'])->whereUuid('case')->name('my.cases.hearings.index');
        Route::get('my/hearings', [MyHearingController::class, 'index'])->name('my.hearings.index');
        Route::get('my/documents', [MyDocumentController::class, 'index'])->name('my.documents.index');
        Route::get('my/documents/{document}', [MyDocumentController::class, 'show'])->whereUuid('document')->name('my.documents.show');
        Route::get('my/documents/{document}/download', [MyDocumentController::class, 'download'])->whereUuid('document')->name('my.documents.download');
        Route::get('my/documents/{document}/preview', [MyDocumentController::class, 'preview'])->whereUuid('document')->name('my.documents.preview');
        Route::post('invitations/{token}/accept', [InvitationController::class, 'accept'])
            ->middleware('throttle:invitations')->name('invitations.accept');

        // Client fees (Phase 13): my invoices and receipts, read-only (ClientFeeAccess).
        Route::middleware('feature:billing')->group(function () {
            Route::get('my/fees', [MyFeeController::class, 'index'])->name('my.fees.index');
            Route::get('my/fees/{fee}', [MyFeeController::class, 'show'])->whereUuid('fee')->name('my.fees.show');
            Route::get('my/fees/{fee}/pdf', [MyFeeController::class, 'pdf'])->whereUuid('fee')->name('my.fees.pdf');
            Route::get('my/payments', [MyFeeController::class, 'payments'])->name('my.payments.index');
            Route::get('my/payments/{payment}/receipt', [MyFeeController::class, 'receipt'])->whereUuid('payment')->name('my.payments.receipt');
        });

        // Phase 17 group C: the client's own platform referral code, invite history and rewards.
        require __DIR__.'/my-referrals.php';
    });

    // ── Messaging and groups (Phase 14, docs/MESSAGING_AND_COMMUNITY.md) ─
    // Advocates and clients; who may talk to whom is decided by App\Services\Messaging\Contacts and
    // ConversationAccess (out of scope = 404). Writes by advocates pass the "subscription" middleware.
    $people = 'permission:'.Permission::AccessAdvocatePortal->value.'|'.Permission::AccessClientPortal->value;
    $advocates = 'permission:'.Permission::AccessAdvocatePortal->value;
    Route::middleware([$people, 'feature:messaging', 'subscription'])->prefix('chat')->name('chat.')->group(function () use ($advocates) {
        Route::get('conversations', [ConversationController::class, 'index'])->name('conversations.index');
        Route::get('unread', [ConversationController::class, 'unread'])->name('unread');
        Route::get('contacts', [ConversationController::class, 'contacts'])->name('contacts');
        Route::post('conversations/direct', [ConversationController::class, 'direct'])->middleware('throttle:chat-write')->name('conversations.direct');
        Route::post('cases/{case}/conversation', [ConversationController::class, 'forCase'])->whereUuid('case')->middleware($advocates)->name('cases.conversation');
        Route::post('my-cases/{case}/conversation', [ConversationController::class, 'forMyCase'])->whereUuid('case')
            ->middleware('permission:'.Permission::AccessClientPortal->value)->name('my-cases.conversation');
        Route::post('heartbeat', [ConversationController::class, 'heartbeat'])->middleware('throttle:chat-typing')->name('heartbeat');
        Route::get('search', [MessageController::class, 'search'])->name('search');
        Route::get('settings', [ChatSettingsController::class, 'show'])->name('settings.show');
        Route::put('settings', [ChatSettingsController::class, 'update'])->name('settings.update');
        Route::get('blocks', [ChatSettingsController::class, 'blocks'])->name('blocks.index');
        Route::post('blocks', [ChatSettingsController::class, 'block'])->name('blocks.store');
        Route::delete('blocks/{user}', [ChatSettingsController::class, 'unblock'])->whereUuid('user')->name('blocks.destroy');

        Route::prefix('conversations/{conversation}')->whereUuid('conversation')->name('conversations.')->group(function () {
            Route::get('/', [ConversationController::class, 'show'])->name('show');
            Route::patch('settings', [ConversationController::class, 'settings'])->name('settings');
            Route::post('read', [ConversationController::class, 'read'])->name('read');
            Route::post('delivered', [ConversationController::class, 'delivered'])->name('delivered');
            Route::post('typing', [ConversationController::class, 'typing'])->middleware('throttle:chat-typing')->name('typing');
            Route::get('media', [ConversationController::class, 'media'])->name('media');
            Route::get('messages', [MessageController::class, 'index'])->name('messages.index');
            Route::post('messages', [MessageController::class, 'store'])->middleware('throttle:chat-send')->name('messages.store');
        });
        Route::prefix('messages/{message}')->whereUuid('message')->name('messages.')->middleware('throttle:chat-write')->group(function () {
            Route::patch('/', [MessageController::class, 'update'])->name('update');
            Route::delete('/', [MessageController::class, 'destroy'])->name('destroy');
            Route::post('reactions', [MessageController::class, 'react'])->name('reactions.store');
            Route::delete('reactions', [MessageController::class, 'unreact'])->name('reactions.destroy');
            Route::post('forward', [MessageController::class, 'forward'])->name('forward');
            Route::post('pin', [MessageController::class, 'pin'])->name('pin');
            Route::delete('pin', [MessageController::class, 'unpin'])->name('unpin');
        });
        Route::get('attachments/{attachment}', [MessageController::class, 'attachment'])->whereUuid('attachment')->name('attachments.show');

        // Groups: advocates only.
        Route::middleware($advocates)->group(function () {
            Route::post('groups', [GroupController::class, 'store'])->middleware('throttle:chat-write')->name('groups.store');
            Route::get('groups/discover', [GroupController::class, 'discover'])->name('groups.discover');
            Route::get('group-invitations', [GroupController::class, 'invitations'])->name('invitations.index');
            Route::post('group-invitations/{invitation}', [GroupController::class, 'answer'])->whereUuid('invitation')->name('invitations.answer');
            Route::prefix('groups/{group}')->whereUuid('group')->name('groups.')->middleware('throttle:chat-write')->group(function () {
                Route::get('/', [GroupController::class, 'show'])->name('show');
                Route::patch('/', [GroupController::class, 'update'])->name('update');
                Route::get('photo', [GroupController::class, 'photo'])->name('photo.show');
                Route::post('photo', [GroupController::class, 'storePhoto'])->name('photo.store');
                Route::delete('photo', [GroupController::class, 'destroyPhoto'])->name('photo.destroy');
                Route::post('join', [GroupController::class, 'join'])->name('join');
                Route::get('requests', [GroupController::class, 'requests'])->name('requests.index');
                Route::post('requests/{pending}', [GroupController::class, 'decide'])->whereUuid('pending')->name('requests.decide');
                Route::post('members', [GroupController::class, 'invite'])->name('members.store');
                Route::patch('members/{user}', [GroupController::class, 'setRole'])->whereUuid('user')->name('members.update');
                Route::delete('members/{user}', [GroupController::class, 'removeMember'])->whereUuid('user')->name('members.destroy');
                Route::post('leave', [GroupController::class, 'leave'])->name('leave');
                Route::post('transfer', [GroupController::class, 'transfer'])->name('transfer');
            });
        });
    });

    // Reports (messages, groups, people, posts, comments): stored with a snapshot for moderators.
    Route::post('reports', [ChatSettingsController::class, 'report'])->middleware([$people, 'subscription', 'throttle:reports'])->name('reports.store');

    // ── Community (Phase 14): advocates only ─────────────────────────────
    Route::middleware([$advocates, 'feature:community', 'subscription'])->prefix('community')->name('community.')->group(function () {
        Route::get('/', [CommunityController::class, 'overview'])->name('overview');
        Route::get('posts', [CommunityController::class, 'index'])->name('posts.index');
        Route::post('posts', [CommunityController::class, 'store'])->middleware('throttle:community-write')->name('posts.store');
        Route::get('following', [CommunityController::class, 'following'])->name('following');
        Route::get('files/{file}', [CommunityController::class, 'attachment'])->whereUuid('file')->name('files.show');
        Route::prefix('posts/{post}')->whereUuid('post')->name('posts.')->group(function () {
            Route::get('/', [CommunityController::class, 'show'])->name('show');
            Route::patch('/', [CommunityController::class, 'update'])->middleware('throttle:community-write')->name('update');
            Route::delete('/', [CommunityController::class, 'destroy'])->name('destroy');
            Route::post('like', [CommunityController::class, 'like'])->name('like');
            Route::delete('like', [CommunityController::class, 'like'])->name('unlike');
            Route::post('bookmark', [CommunityController::class, 'bookmark'])->name('bookmark');
            Route::delete('bookmark', [CommunityController::class, 'bookmark'])->name('unbookmark');
            Route::get('comments', [CommunityController::class, 'comments'])->name('comments.index');
            Route::post('comments', [CommunityController::class, 'storeComment'])->middleware('throttle:community-write')->name('comments.store');
            Route::post('accept', [CommunityController::class, 'accept'])->name('accept');
        });
        Route::prefix('comments/{comment}')->whereUuid('comment')->name('comments.')->group(function () {
            Route::patch('/', [CommunityController::class, 'updateComment'])->middleware('throttle:community-write')->name('update');
            Route::delete('/', [CommunityController::class, 'destroyComment'])->name('destroy');
            Route::post('like', [CommunityController::class, 'likeComment'])->name('like');
            Route::delete('like', [CommunityController::class, 'likeComment'])->name('unlike');
        });
        Route::get('advocates/{advocate}', [CommunityController::class, 'advocate'])->whereUuid('advocate')->name('advocates.show');
        Route::post('advocates/{advocate}/follow', [CommunityController::class, 'follow'])->whereUuid('advocate')->name('advocates.follow');
        Route::delete('advocates/{advocate}/follow', [CommunityController::class, 'follow'])->whereUuid('advocate')->name('advocates.unfollow');
    });

    // ── Super Admin moderation (Phase 14, web only) ───────────────────────
    // No endpoint here opens a private conversation; reports carry their own snapshot.
    Route::middleware(['admin:moderation', 'throttle:admin-api'])->prefix('admin/moderation')->name('admin.moderation.')->group(function () {
        Route::get('/', [ModerationController::class, 'overview'])->name('overview');
        Route::get('reports', [ModerationController::class, 'reports'])->name('reports.index');
        Route::get('reports/{report}', [ModerationController::class, 'showReport'])->whereUuid('report')->name('reports.show');
        Route::post('reports/{report}/action', [ModerationController::class, 'act'])->whereUuid('report')->name('reports.act');
        Route::get('posts', [ModerationController::class, 'posts'])->name('posts.index');
        Route::post('posts/{post}', [ModerationController::class, 'setPost'])->whereUuid('post')->name('posts.set');
        Route::post('comments/{comment}', [ModerationController::class, 'setComment'])->whereUuid('comment')->name('comments.set');
        Route::post('groups/{group}', [ModerationController::class, 'setGroup'])->whereUuid('group')->name('groups.set');
        Route::get('users/{user}', [ModerationController::class, 'user'])->whereUuid('user')->name('users.show');
        Route::post('users/{user}/action', [ModerationController::class, 'userAction'])->whereUuid('user')->middleware('admin:moderation.suspend')->name('users.act');
        Route::post('restrictions/{restriction}/lift', [ModerationController::class, 'lift'])->whereUuid('restriction')->name('restrictions.lift');
        Route::get('history', [ModerationController::class, 'history'])->name('history');
        Route::get('guidelines', [ModerationController::class, 'guidelines'])->name('guidelines.show');
        Route::put('guidelines', [ModerationController::class, 'updateGuidelines'])->name('guidelines.update');
        Route::get('categories', [ModerationController::class, 'categories'])->name('categories.index');
        Route::post('categories', [ModerationController::class, 'saveCategory'])->name('categories.store');
        Route::patch('categories/{category}', [ModerationController::class, 'saveCategory'])->whereUuid('category')->name('categories.update');
    });

    // ── Phase 16: Super Admin console and admin invitations (routes/api/admin.php) ──
    require __DIR__.'/admin.php';
    // ── Phase 19: account sessions and devices (routes/api/account-security.php) ──
    require __DIR__.'/account-security.php';
});
