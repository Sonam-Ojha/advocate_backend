<?php

/*
| Phase 17 group C (Super Admin): platform referral program, campaigns, referrals, rewards and referral analytics. Required from
| routes/api/admin.php. Contract: docs/REFERRAL_AND_REWARDS.md. Every route: `admin:referrals.<action>` + `throttle:admin-api`;
| the settings change and reward revocation add `admin.reauth`; the CSV export needs `analytics.export` + `admin.reauth`.
*/

use App\Http\Controllers\Api\V1\Admin\Business\ReferralAdminController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/referrals')->name('admin.referrals.')->middleware('throttle:admin-api')->controller(ReferralAdminController::class)->group(function () {
    Route::get('/', 'index')->middleware('admin:referrals.view')->name('index');
    Route::get('analytics', 'analytics')->middleware('admin:referrals.view')->name('analytics');
    Route::get('export', 'export')->middleware(['admin:analytics.export', 'admin.reauth'])->name('export');

    Route::get('settings', 'settings')->middleware('admin:referrals.view')->name('settings.show');
    Route::put('settings', 'updateSettings')->middleware(['admin:referrals.edit', 'admin.reauth'])->name('settings.update');

    Route::get('campaigns', 'campaigns')->middleware('admin:referrals.view')->name('campaigns.index');
    Route::post('campaigns', 'storeCampaign')->middleware('admin:referrals.edit')->name('campaigns.store');
    Route::patch('campaigns/{campaign}', 'updateCampaign')->whereUuid('campaign')->middleware('admin:referrals.edit')->name('campaigns.update');

    Route::get('rewards', 'rewards')->middleware('admin:referrals.view')->name('rewards.index');
    Route::post('rewards/{reward}/revoke', 'revoke')->whereUuid('reward')->middleware(['admin:referrals.edit', 'admin.reauth'])->name('rewards.revoke');
});
