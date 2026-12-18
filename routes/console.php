<?php

use App\Models\AuthEvent;
use App\Models\NotificationDelivery;
use App\Models\OtpCode;
use App\Models\SmsDelivery;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Scheduled tasks
|--------------------------------------------------------------------------
| Run locally with `php artisan schedule:work` (included in `php artisan dev`).
| In production a single cron entry runs `php artisan schedule:run` every minute.
*/

// Remove expired Sanctum personal access tokens.
Schedule::command('sanctum:prune-expired --hours=24')->daily()->onOneServer();

// Keep the failed-jobs table bounded.
Schedule::command('queue:prune-failed --hours=168')->daily()->onOneServer();

// Count one-time codes that expired unused (Super Admin analytics) before they are pruned.
Schedule::command('legalworkspace:record-otp-expiries')->everyTenMinutes()->withoutOverlapping()->onOneServer();

// Delete one-time codes a day after they expire (see OtpCode::prunable()), and
// authentication events / SMS records / notification deliveries past their retention period.
Schedule::command('model:prune', ['--model' => [OtpCode::class, AuthEvent::class, SmsDelivery::class, NotificationDelivery::class]])->daily()->onOneServer();

// Recompute advocate-wise case and client counts (Super Admin analytics).
Schedule::command('legalworkspace:refresh-advocate-statistics')->dailyAt('02:30')->onOneServer();

// Hearing reminders (Phase 07): claim the reminders that are due and queue one job each.
Schedule::command('legalworkspace:send-hearing-reminders')->everyMinute()->withoutOverlapping()->onOneServer();

// Chambers (Phase 08): expire unanswered invitations; recompute chamber statistics (Super Admin analytics).
Schedule::command('legalworkspace:expire-chamber-invitations')->hourly()->withoutOverlapping()->onOneServer();
Schedule::command('legalworkspace:refresh-chamber-statistics')->dailyAt('02:40')->onOneServer();

// Subscriptions (Phase 11): expiry reminders (7, 3 and 1 days before by default), grace and read-only notices.
// Hearing reminders above are independent of this and keep running for every advocate.
Schedule::command('legalworkspace:send-subscription-reminders')->hourly()->withoutOverlapping()->onOneServer();
// Phase 17 (D4, D7): time-based subscription status changes, scheduled plan changes and the free-launch transition.
Schedule::command('legalworkspace:subscription-transitions')->hourly()->withoutOverlapping()->onOneServer();
// Phase 17 (D8): daily payment reconciliation with the configured gateway (the mock sandbox in development).
Schedule::command('legalworkspace:reconcile-payments')->dailyAt('04:20')->timezone('Asia/Kolkata')->withoutOverlapping()->onOneServer();

// Client fees (Phase 13): reminders to clients before and after the due date, overdue notices to advocates.
Schedule::command('legalworkspace:send-fee-reminders')->dailyAt('09:00')->timezone('Asia/Kolkata')->withoutOverlapping()->onOneServer();

// Phase 17 (D14): write the cached activity days and feature usage counters; prune them after the retention period.
Schedule::command('legalworkspace:flush-usage-analytics')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('legalworkspace:prune-usage-analytics')->dailyAt('03:10')->onOneServer();

// Phase 18: scheduled notification campaigns (and sends a worker left unfinished).
Schedule::command('legalworkspace:send-campaigns')->everyMinute()->withoutOverlapping()->onOneServer();

// Phase 19 (D7–D10, docs/SYSTEM_OPERATIONS.md): scheduler heartbeat, health checks with alerts to the system admins, the daily
// backup (at the hour set in the console, when backups are on; retention after each run), pruning of old health runs and error
// occurrences, and a weekly storage scan that only reports.
Schedule::command('legalworkspace:heartbeat')->everyMinute()->onOneServer();
Schedule::command('legalworkspace:health-check')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('legalworkspace:backup --scheduled')->hourly()->withoutOverlapping(120)->onOneServer();
Schedule::command('legalworkspace:prune-system-records')->dailyAt('03:20')->onOneServer();
Schedule::command('legalworkspace:storage-scan')->weeklyOn(0, '03:40')->withoutOverlapping()->onOneServer();
