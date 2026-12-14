<?php

/*
| Phase 16, module group A: advocates, advocate verification, clients, account deletion requests (admin and user side).
| Required from routes/api/admin.php inside the `auth:sanctum` + `active` group. Admin routes: prefix `admin/…`, middleware
| `admin:<permission>` + `throttle:admin-api` (+ `admin.reauth` for sensitive actions). User-side routes keep the usual
| `permission:portal.*.access` checks (and `subscription` / `feature:` where the module needs them).
*/

use App\Enums\Permission;
use App\Http\Controllers\Api\V1\Account\People\DeletionRequestController;
use App\Http\Controllers\Api\V1\Account\People\VerificationController;
use App\Http\Controllers\Api\V1\Admin\People\AdvocateAdminController;
use App\Http\Controllers\Api\V1\Admin\People\ClientAdminController;
use App\Http\Controllers\Api\V1\Admin\People\VerificationAdminController;
use Illuminate\Support\Facades\Route;

// ── User side: an advocate's own verification (web and app). Not behind `subscription`: verification is account-level. ──
Route::middleware('permission:'.Permission::AccessAdvocatePortal->value)->prefix('account/verification')->name('account.verification.')
    ->group(function () {
        $submissions = 'throttle:'.max(1, (int) config('legalworkspace.people.verification.submissions_per_hour', 10)).',60';
        Route::get('/', [VerificationController::class, 'show'])->name('show');
        Route::post('/', [VerificationController::class, 'store'])->middleware($submissions)->name('store');
        Route::post('documents', [VerificationController::class, 'addDocuments'])->middleware($submissions)->name('documents.store');
        Route::post('cancel', [VerificationController::class, 'cancel'])->name('cancel');
        Route::get('documents/{document}', [VerificationController::class, 'document'])->whereUuid('document')->name('documents.show');
    });

// ── User side: account deletion request (advocates and clients; admin accounts are refused by the service). ──
Route::middleware('permission:'.Permission::AccessAdvocatePortal->value.'|'.Permission::AccessClientPortal->value)
    ->prefix('account/deletion-request')->name('account.deletion-request.')->group(function () {
        Route::get('/', [DeletionRequestController::class, 'show'])->name('show');
        Route::post('/', [DeletionRequestController::class, 'store'])
            ->middleware('throttle:'.max(1, (int) config('legalworkspace.people.deletion.requests_per_hour', 5)).',60')->name('store');
        Route::post('cancel', [DeletionRequestController::class, 'cancel'])->name('cancel');
    });

Route::prefix('admin')->name('admin.')->middleware('throttle:admin-api')->group(function () {
    // ── Advocates ──
    Route::prefix('advocates')->name('advocates.')->controller(AdvocateAdminController::class)->group(function () {
        Route::get('/', 'index')->middleware('admin:advocates.view')->name('index');
        Route::get('export', 'export')->middleware(['admin:advocates.export', 'admin.reauth'])->name('export');
        Route::post('bulk', 'bulk')->middleware(['admin:advocates.suspend', 'admin.reauth'])->name('bulk');
        Route::get('deletion-requests', 'deletionRequests')->middleware('admin:advocates.view')->name('deletion-requests.index');
        Route::post('deletion-requests/{deletion}/approve', 'approveDeletion')->whereUuid('deletion')
            ->middleware(['admin:advocates.edit', 'admin.reauth'])->name('deletion-requests.approve');
        Route::post('deletion-requests/{deletion}/decline', 'declineDeletion')->whereUuid('deletion')
            ->middleware('admin:advocates.edit')->name('deletion-requests.decline');
        Route::get('{user}', 'show')->whereUuid('user')->middleware('admin:advocates.view')->name('show');
        Route::post('{user}/suspend', 'suspend')->whereUuid('user')->middleware(['admin:advocates.suspend', 'admin.reauth'])->name('suspend');
        Route::post('{user}/restore', 'restore')->whereUuid('user')->middleware(['admin:advocates.suspend', 'admin.reauth'])->name('restore');
        Route::post('{user}/revoke-sessions', 'revokeSessions')->whereUuid('user')->middleware(['admin:advocates.suspend', 'admin.reauth'])->name('revoke-sessions');
        Route::post('{user}/restrict', 'restrict')->whereUuid('user')->middleware(['admin:advocates.suspend', 'admin.reauth'])->name('restrict');
        Route::post('{user}/notes', 'storeNote')->whereUuid('user')->middleware('admin:advocates.edit')->name('notes.store');
    });
    Route::post('advocates/{user}/require-reverification', [VerificationAdminController::class, 'requireReverification'])
        ->whereUuid('user')->middleware('admin:verification.approve')->name('advocates.require-reverification');

    // ── Advocate verification (manual review) ──
    Route::prefix('verification')->name('verification.')->controller(VerificationAdminController::class)->group(function () {
        Route::get('/', 'index')->middleware('admin:verification.view')->name('index');
        Route::get('{verification}', 'show')->whereUuid('verification')->middleware('admin:verification.view')->name('show');
        Route::get('{verification}/documents/{document}', 'document')->whereUuid(['verification', 'document'])
            ->middleware('admin:verification.view')->name('documents.show');
        Route::post('{verification}/approve', 'approve')->whereUuid('verification')->middleware('admin:verification.approve')->name('approve');
        Route::post('{verification}/reject', 'reject')->whereUuid('verification')->middleware('admin:verification.approve')->name('reject');
        Route::post('{verification}/request-info', 'requestInfo')->whereUuid('verification')->middleware('admin:verification.approve')->name('request-info');
    });

    // ── Clients ──
    Route::prefix('clients')->name('clients.')->controller(ClientAdminController::class)->group(function () {
        Route::get('/', 'index')->middleware('admin:clients.view')->name('index');
        Route::get('export', 'export')->middleware(['admin:clients.export', 'admin.reauth'])->name('export');
        Route::post('bulk', 'bulk')->middleware(['admin:clients.suspend', 'admin.reauth'])->name('bulk');
        Route::get('deletion-requests', 'deletionRequests')->middleware('admin:clients.view')->name('deletion-requests.index');
        Route::post('deletion-requests/{deletion}/approve', 'approveDeletion')->whereUuid('deletion')
            ->middleware(['admin:clients.edit', 'admin.reauth'])->name('deletion-requests.approve');
        Route::post('deletion-requests/{deletion}/decline', 'declineDeletion')->whereUuid('deletion')
            ->middleware('admin:clients.edit')->name('deletion-requests.decline');
        Route::get('{user}', 'show')->whereUuid('user')->middleware('admin:clients.view')->name('show');
        Route::post('{user}/suspend', 'suspend')->whereUuid('user')->middleware(['admin:clients.suspend', 'admin.reauth'])->name('suspend');
        Route::post('{user}/restore', 'restore')->whereUuid('user')->middleware(['admin:clients.suspend', 'admin.reauth'])->name('restore');
        Route::post('{user}/revoke-sessions', 'revokeSessions')->whereUuid('user')->middleware(['admin:clients.suspend', 'admin.reauth'])->name('revoke-sessions');
        Route::post('{user}/notes', 'storeNote')->whereUuid('user')->middleware('admin:clients.edit')->name('notes.store');
    });
});
