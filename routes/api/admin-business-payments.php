<?php

/*
| Phase 17 group B (Super Admin): transactions, refunds, disputes, reconciliation, coupons, invoices, provider status,
| billing / tax and reminder settings. Required from routes/api/admin.php; every route uses `admin:<module>.<action>` +
| `throttle:admin-api`; refunds, exports and settings writes add `admin.reauth`. Account-level data only, contacts masked.
| Contract: docs/PAYMENT_ARCHITECTURE.md, docs/BILLING_AND_INVOICES.md.
*/

use App\Http\Controllers\Api\V1\Admin\Business\BillingConfigAdminController;
use App\Http\Controllers\Api\V1\Admin\Business\CouponAdminController;
use App\Http\Controllers\Api\V1\Admin\Business\InvoiceAdminController;
use App\Http\Controllers\Api\V1\Admin\Business\PaymentAdminController;
use App\Http\Controllers\Api\V1\Admin\Business\RefundAdminController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->middleware('throttle:admin-api')->group(function () {
    // ── Payments, refunds, disputes, reconciliation (D8, §15) ──
    Route::prefix('payments')->name('payments.')->group(function () {
        Route::get('/', [PaymentAdminController::class, 'index'])->middleware('admin:payments.view')->name('index');
        Route::get('failed', [PaymentAdminController::class, 'failed'])->middleware('admin:payments.view')->name('failed');
        Route::get('export', [PaymentAdminController::class, 'export'])->middleware(['admin:payments.export', 'admin.reauth'])->name('export');
        Route::get('providers', [PaymentAdminController::class, 'providers'])->middleware('admin:payments.view')->name('providers');
        Route::get('reconciliation', [PaymentAdminController::class, 'reconciliation'])->middleware('admin:payments.view')->name('reconciliation');
        Route::post('reconciliation/run', [PaymentAdminController::class, 'runReconciliation'])->middleware('admin:payments.edit')->name('reconciliation.run');

        Route::get('refunds', [RefundAdminController::class, 'index'])->middleware('admin:payments.view')->name('refunds.index');
        Route::post('refunds/{refund}/sync', [RefundAdminController::class, 'sync'])->whereUuid('refund')->middleware('admin:payments.refund')->name('refunds.sync');
        Route::get('refunds/{refund}/credit-note', [RefundAdminController::class, 'creditNote'])->whereUuid('refund')->middleware('admin:invoices.view')->name('refunds.credit-note');
        Route::get('disputes', [RefundAdminController::class, 'disputes'])->middleware('admin:payments.view')->name('disputes.index');
        Route::patch('disputes/{dispute}', [RefundAdminController::class, 'updateDispute'])->whereUuid('dispute')->middleware('admin:payments.edit')->name('disputes.update');

        Route::get('{payment}', [PaymentAdminController::class, 'show'])->whereUuid('payment')->middleware('admin:payments.view')->name('show');
        Route::post('{payment}/reconcile', [PaymentAdminController::class, 'reconcile'])->whereUuid('payment')->middleware('admin:payments.edit')->name('reconcile');
        Route::post('{payment}/refunds', [RefundAdminController::class, 'store'])->whereUuid('payment')->middleware(['admin:payments.refund', 'admin.reauth'])->name('refunds.store');
        Route::post('{payment}/disputes', [RefundAdminController::class, 'storeDispute'])->whereUuid('payment')->middleware('admin:payments.edit')->name('disputes.store');
    });

    // ── Coupons (D10) ──
    Route::prefix('coupons')->name('coupons.')->controller(CouponAdminController::class)->group(function () {
        Route::get('/', 'index')->middleware('admin:coupons.view')->name('index');
        Route::get('usage', 'totals')->middleware('admin:coupons.view')->name('usage');
        Route::post('/', 'store')->middleware('admin:coupons.edit')->name('store');
        Route::get('{coupon}', 'show')->whereUuid('coupon')->middleware('admin:coupons.view')->name('show');
        Route::patch('{coupon}', 'update')->whereUuid('coupon')->middleware('admin:coupons.edit')->name('update');
        Route::post('{coupon}/status', 'status')->whereUuid('coupon')->middleware('admin:coupons.edit')->name('status');
        Route::get('{coupon}/redemptions', 'redemptions')->whereUuid('coupon')->middleware('admin:coupons.view')->name('redemptions');
    });

    // ── Invoices (D12) ──
    Route::prefix('invoices')->name('invoices.')->controller(InvoiceAdminController::class)->group(function () {
        Route::get('/', 'index')->middleware('admin:invoices.view')->name('index');
        Route::get('export', 'export')->middleware(['admin:invoices.export', 'admin.reauth'])->name('export');
        Route::get('{invoice}', 'show')->whereUuid('invoice')->middleware('admin:invoices.view')->name('show');
        Route::get('{invoice}/download', 'download')->whereUuid('invoice')->middleware('admin:invoices.view')->name('download');
    });

    // ── Billing and tax settings (D12), renewal reminders (D11) ──
    Route::prefix('billing-settings')->name('billing-settings.')->controller(BillingConfigAdminController::class)->group(function () {
        Route::get('invoices', 'invoices')->middleware('admin:billing.view')->name('invoices.show');
        Route::put('invoices', 'updateInvoices')->middleware(['admin:billing.edit', 'admin.reauth'])->name('invoices.update');
        Route::get('reminders', 'reminders')->middleware('admin:billing.view')->name('reminders.show');
        Route::put('reminders', 'updateReminders')->middleware(['admin:billing.edit', 'admin.reauth'])->name('reminders.update');
    });
});
