<?php

/*
| Phase 17 group C (advocate side): the advocate's own platform referral code and referral history. Inside the advocate billing group of v1.php.
| Contract: docs/REFERRAL_AND_REWARDS.md. Clients use the same controller under /my/referral (routes/api/my-referrals.php).
*/

use App\Http\Controllers\Api\V1\Referrals\MyReferralController;
use Illuminate\Support\Facades\Route;

Route::controller(MyReferralController::class)->prefix('referral')->name('referral.')->group(function () {
    Route::get('/', 'show')->name('show');
    Route::get('referrals', 'referrals')->name('referrals');
    Route::get('rewards', 'rewards')->name('rewards');
});
