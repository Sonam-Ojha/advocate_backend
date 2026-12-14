<?php

/*
| Phase 16 — Super Admin console (docs/PHASE_16_PLAN.md, docs/ADMIN_SECURITY.md). Required from routes/api/v1.php inside the
| `auth:sanctum` + `active` group. Every route carries `admin:<permission>` (web cookie session, active admin row, admin
| session flag, permission; writes are audited) and the `admin-api` rate limit; sensitive ones add `admin.reauth`.
*/

use App\Http\Controllers\Api\V1\Account\AdminInvitationController as MyAdminInvitationController;
use App\Http\Controllers\Api\V1\Admin\AdminAuditController;
use App\Http\Controllers\Api\V1\Admin\AdminDashboardController;
use App\Http\Controllers\Api\V1\Admin\AdminRoleController;
use App\Http\Controllers\Api\V1\Admin\AdminSearchController;
use App\Http\Controllers\Api\V1\Admin\AdminSessionController;
use App\Http\Controllers\Api\V1\Admin\AdminUserController;
use Illuminate\Support\Facades\Route;

// ── An advocate's own admin invitations (they answer in their own session) ──
Route::prefix('account/admin-invitations')->name('account.admin-invitations.')->group(function () {
    Route::get('/', [MyAdminInvitationController::class, 'index'])->name('index');
    Route::post('{invitation}/accept', [MyAdminInvitationController::class, 'accept'])->whereUuid('invitation')->name('accept');
    Route::post('{invitation}/reject', [MyAdminInvitationController::class, 'reject'])->whereUuid('invitation')->name('reject');
});

Route::prefix('admin')->name('admin.')->middleware('throttle:admin-api')->group(function () {
    // Session: who am I, re-authentication, leave the console.
    Route::get('dashboard', [AdminDashboardController::class, 'show'])->middleware('admin:dashboard.view')->name('dashboard');
    Route::get('search', AdminSearchController::class)->middleware(['admin:any', 'throttle:search'])->name('search');
    Route::get('session', [AdminSessionController::class, 'show'])->middleware('admin:pending')->name('session.show');
    Route::post('session/reauth', [AdminSessionController::class, 'reauth'])->middleware(['admin:any', 'throttle:admin-reauth'])->name('session.reauth');
    Route::post('session/end', [AdminSessionController::class, 'end'])->middleware('admin:pending')->name('session.end');

    // Admin roles and permissions.
    Route::get('roles', [AdminRoleController::class, 'index'])->middleware('admin:roles.view')->name('roles.index');
    Route::post('roles', [AdminRoleController::class, 'store'])->middleware(['admin:roles.edit', 'admin.reauth'])->name('roles.store');
    Route::patch('roles/{role}', [AdminRoleController::class, 'update'])->whereUuid('role')->middleware(['admin:roles.edit', 'admin.reauth'])->name('roles.update');
    Route::delete('roles/{role}', [AdminRoleController::class, 'destroy'])->whereUuid('role')->middleware(['admin:roles.edit', 'admin.reauth'])->name('roles.destroy');

    // Admin accounts and invitations.
    Route::get('admins', [AdminUserController::class, 'index'])->middleware('admin:admins.view')->name('admins.index');
    Route::post('admins', [AdminUserController::class, 'store'])->middleware(['admin:admins.create', 'admin.reauth'])->name('admins.store');
    Route::post('admins/invitations', [AdminUserController::class, 'invite'])->middleware(['admin:admins.create', 'admin.reauth'])->name('admins.invite');
    Route::delete('admins/invitations/{invitation}', [AdminUserController::class, 'cancelInvitation'])->whereUuid('invitation')->middleware('admin:admins.create')->name('admins.invitations.cancel');
    Route::patch('admins/{admin}/role', [AdminUserController::class, 'changeRole'])->whereUuid('admin')->middleware(['admin:admins.edit', 'admin.reauth'])->name('admins.role');
    Route::post('admins/{admin}/status', [AdminUserController::class, 'setStatus'])->whereUuid('admin')->middleware(['admin:admins.suspend', 'admin.reauth'])->name('admins.status');
    Route::post('admins/{admin}/transfer-ownership', [AdminUserController::class, 'transferOwnership'])->whereUuid('admin')->middleware(['admin:any', 'admin.reauth'])->name('admins.transfer');

    // Audit log (append-only).
    Route::get('audit', [AdminAuditController::class, 'index'])->middleware('admin:audit.view')->name('audit.index');
    Route::get('audit/export', [AdminAuditController::class, 'export'])->middleware(['admin:audit.export', 'admin.reauth'])->name('audit.export');
});

// Phase 16 module groups (one file each).
require __DIR__.'/admin-people.php';
require __DIR__.'/admin-platform.php';
require __DIR__.'/admin-content.php';
require __DIR__.'/admin-community.php';

// Phase 17 — business, subscriptions, payments and analytics (docs/PHASE_17_PLAN.md D19).
require __DIR__.'/admin-business-subscriptions.php';
require __DIR__.'/admin-business-payments.php';
require __DIR__.'/admin-business-growth.php';
require __DIR__.'/admin-business-analytics.php';
require __DIR__.'/admin-business-reports.php';
// Phase 18: remote configuration and platform control.
require __DIR__.'/admin-control.php';
// Phase 19: security center and system operations.
require __DIR__.'/admin-security.php';
require __DIR__.'/admin-system.php';
