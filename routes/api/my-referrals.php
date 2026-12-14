<?php

/*
| Phase 17 group C (client side): a client's own platform referral code, invite history and rewards. Required from v1.php inside
| the client portal group. Contract: docs/REFERRAL_AND_REWARDS.md.
*/

use App\Http\Controllers\Api\V1\Referrals\MyReferralController;
use Illuminate\Support\Facades\Route;

Route::controller(MyReferralController::class)->prefix('my/referral')->name('my.referral.')->group(function () {
    Route::get('/', 'show')->name('show');
    Route::get('referrals', 'referrals')->name('referrals');
    Route::get('rewards', 'rewards')->name('rewards');
});
