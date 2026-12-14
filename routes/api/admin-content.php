<?php

/*
| Phase 16, module group C: announcements, support tickets, feedback / feature requests, CMS pages (admin and user side).
| Required from routes/api/admin.php inside the `auth:sanctum` + `active` group. Admin routes: prefix `admin/…`, middleware
| `admin:<permission>` + `throttle:admin-api` (+ `admin.reauth` for sensitive actions). User-side routes keep the usual
| `permission:portal.*.access` checks (and `subscription` / `feature:` where the module needs them).
|
| User-side routes stay outside the `subscription` middleware on purpose: like billing, an advocate in read-only mode must still
| be able to read announcements and reach support.
*/

use App\Enums\CmsPageKey;
use App\Enums\Permission;
use App\Http\Controllers\Api\V1\Admin\AnnouncementAdminController;
use App\Http\Controllers\Api\V1\Admin\CmsPageAdminController;
use App\Http\Controllers\Api\V1\Admin\FeedbackAdminController;
use App\Http\Controllers\Api\V1\Admin\SupportTicketAdminController;
use App\Http\Controllers\Api\V1\Content\AnnouncementController;
use App\Http\Controllers\Api\V1\Content\FeedbackController;
use App\Http\Controllers\Api\V1\Content\SupportTicketController;
use Illuminate\Support\Facades\Route;

// ── User side: advocates and clients (web and app) ──
Route::middleware('permission:'.Permission::AccessAdvocatePortal->value.'|'.Permission::AccessClientPortal->value)->group(function () {
    Route::prefix('announcements')->name('announcements.')->group(function () {
        Route::get('/', [AnnouncementController::class, 'index'])->name('index');
        Route::post('{announcement}/seen', [AnnouncementController::class, 'seen'])->whereUuid('announcement')->name('seen');
        Route::post('{announcement}/acknowledge', [AnnouncementController::class, 'acknowledge'])->whereUuid('announcement')->name('acknowledge');
        Route::post('{announcement}/dismiss', [AnnouncementController::class, 'dismiss'])->whereUuid('announcement')->name('dismiss');
    });

    Route::prefix('support')->name('support.')->group(function () {
        Route::get('options', [SupportTicketController::class, 'meta'])->name('options');
        Route::get('tickets', [SupportTicketController::class, 'index'])->name('tickets.index');
        Route::post('tickets', [SupportTicketController::class, 'store'])->middleware('throttle:10,1')->name('tickets.store');
        Route::prefix('tickets/{ticket}')->whereUuid('ticket')->name('tickets.')->group(function () {
            Route::get('/', [SupportTicketController::class, 'show'])->name('show');
            Route::post('replies', [SupportTicketController::class, 'reply'])->middleware('throttle:30,1')->name('replies.store');
            Route::post('reopen', [SupportTicketController::class, 'reopen'])->middleware('throttle:10,1')->name('reopen');
            Route::post('rating', [SupportTicketController::class, 'rate'])->middleware('throttle:10,1')->name('rating');
        });
        Route::get('attachments/{attachment}', [SupportTicketController::class, 'attachment'])->whereUuid('attachment')->name('attachments.show');
    });

    Route::prefix('feedback')->name('feedback.')->group(function () {
        Route::get('/', [FeedbackController::class, 'index'])->name('index');
        Route::post('/', [FeedbackController::class, 'store'])->middleware('throttle:10,1')->name('store');
        Route::get('{feedback}', [FeedbackController::class, 'show'])->whereUuid('feedback')->name('show');
    });
});

// ── Super Admin console ──
Route::prefix('admin')->name('admin.')->middleware('throttle:admin-api')->group(function () {
    // Announcements.
    Route::prefix('announcements')->name('announcements.')->group(function () {
        Route::get('/', [AnnouncementAdminController::class, 'index'])->middleware('admin:announcements.view')->name('index');
        Route::post('/', [AnnouncementAdminController::class, 'store'])->middleware('admin:announcements.create')->name('store');
        Route::prefix('{announcement}')->whereUuid('announcement')->group(function () {
            Route::get('/', [AnnouncementAdminController::class, 'show'])->middleware('admin:announcements.view')->name('show');
            Route::patch('/', [AnnouncementAdminController::class, 'update'])->middleware('admin:announcements.edit')->name('update');
            Route::delete('/', [AnnouncementAdminController::class, 'destroy'])->middleware('admin:announcements.delete')->name('destroy');
            Route::get('preview', [AnnouncementAdminController::class, 'preview'])->middleware('admin:announcements.view')->name('preview');
            Route::get('stats', [AnnouncementAdminController::class, 'stats'])->middleware('admin:announcements.view')->name('stats');
            // Publishing reaches (and may notify) the whole audience: a bulk action, so the password is asked again.
            Route::post('publish', [AnnouncementAdminController::class, 'publish'])->middleware(['admin:announcements.edit', 'admin.reauth'])->name('publish');
            Route::post('archive', [AnnouncementAdminController::class, 'archive'])->middleware('admin:announcements.edit')->name('archive');
        });
    });

    // Support tickets.
    Route::prefix('support')->name('support.')->group(function () {
        Route::get('options', [SupportTicketAdminController::class, 'options'])->middleware('admin:support.view')->name('options');
        Route::get('statistics', [SupportTicketAdminController::class, 'statistics'])->middleware('admin:support.view')->name('statistics');
        Route::get('tickets', [SupportTicketAdminController::class, 'index'])->middleware('admin:support.view')->name('tickets.index');
        Route::prefix('tickets/{ticket}')->whereUuid('ticket')->name('tickets.')->group(function () {
            Route::get('/', [SupportTicketAdminController::class, 'show'])->middleware('admin:support.view')->name('show');
            Route::post('replies', [SupportTicketAdminController::class, 'reply'])->middleware('admin:support.edit')->name('replies.store');
            Route::post('notes', [SupportTicketAdminController::class, 'note'])->middleware('admin:support.edit')->name('notes.store');
            Route::post('assign', [SupportTicketAdminController::class, 'assign'])->middleware('admin:support.edit')->name('assign');
            Route::patch('priority', [SupportTicketAdminController::class, 'priority'])->middleware('admin:support.edit')->name('priority');
            Route::post('status', [SupportTicketAdminController::class, 'status'])->middleware('admin:support.edit')->name('status');
        });
        Route::get('attachments/{attachment}', [SupportTicketAdminController::class, 'attachment'])->whereUuid('attachment')
            ->middleware('admin:support.view')->name('attachments.show');
    });

    // Feedback and feature requests.
    Route::prefix('feedback')->name('feedback.')->group(function () {
        Route::get('/', [FeedbackAdminController::class, 'index'])->middleware('admin:feedback.view')->name('index');
        Route::prefix('{feedback}')->whereUuid('feedback')->group(function () {
            Route::get('/', [FeedbackAdminController::class, 'show'])->middleware('admin:feedback.view')->name('show');
            Route::get('history', [FeedbackAdminController::class, 'history'])->middleware('admin:feedback.view')->name('history');
            Route::patch('/', [FeedbackAdminController::class, 'update'])->middleware('admin:feedback.edit')->name('update');
            Route::post('duplicate', [FeedbackAdminController::class, 'duplicate'])->middleware('admin:feedback.edit')->name('duplicate');
        });
    });

    // CMS pages (D10). Publishing needs cms.approve; privacy and terms also a fresh re-authentication (checked in the controller).
    Route::prefix('cms')->name('cms.')->group(function () {
        $keys = implode('|', CmsPageKey::values());
        Route::get('pages', [CmsPageAdminController::class, 'index'])->middleware('admin:cms.view')->name('pages.index');
        Route::prefix('pages/{key}')->where(['key' => $keys])->name('pages.')->group(function () {
            Route::get('/', [CmsPageAdminController::class, 'show'])->middleware('admin:cms.view')->name('show');
            Route::get('preview', [CmsPageAdminController::class, 'preview'])->middleware('admin:cms.view')->name('preview');
            Route::put('draft', [CmsPageAdminController::class, 'saveDraft'])->middleware('admin:cms.edit')->name('draft.save');
            Route::delete('draft', [CmsPageAdminController::class, 'discardDraft'])->middleware('admin:cms.edit')->name('draft.discard');
            Route::post('publish', [CmsPageAdminController::class, 'publish'])->middleware('admin:cms.approve')->name('publish');
        });
        Route::get('versions/{version}', [CmsPageAdminController::class, 'version'])->whereUuid('version')->middleware('admin:cms.view')->name('versions.show');
        Route::post('versions/{version}/copy', [CmsPageAdminController::class, 'copy'])->whereUuid('version')->middleware('admin:cms.edit')->name('versions.copy');
    });
});
