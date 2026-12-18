<?php

/*
| Phase 17 group B (advocate side): payment cancel and status check, refunds and credit notes.
| Inside the advocate billing group of v1.php (`auth:sanctum`, `active`, advocate portal; outside the `subscription` check).
| Checkout itself stays `POST billing/checkout` (BillingController, now with `request_id`).
| Contract: docs/PAYMENT_ARCHITECTURE.md.
*/

use App\Http\Controllers\Api\V1\Billing\PaymentController;
use Illuminate\Support\Facades\Route;

Route::controller(PaymentController::class)->group(function () {
    Route::post('payments/{payment}/cancel', 'cancel')->whereUuid('payment')->middleware('throttle:billing-checkout')->name('payments.cancel');
    Route::post('payments/{payment}/verify', 'verify')->whereUuid('payment')->middleware('throttle:billing-checkout')->name('payments.verify');
    Route::get('refunds', 'refunds')->name('refunds.index');
    Route::get('refunds/{refund}/credit-note', 'creditNote')->whereUuid('refund')->name('refunds.credit-note');
});
