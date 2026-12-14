<?php

namespace App\Services\Auth;

use App\Enums\AuthEventType;
use App\Enums\SmsDeliveryStatus;
use App\Models\AuthEvent;
use App\Models\SmsDelivery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Aggregates the tracked authentication data for a period. Used by
 * `php artisan legalworkspace:auth-stats` now and by the Super Admin
 * analytics API in Phase 15. Returns counts only: no identifiers.
 */
class AuthAnalytics
{
    /**
     * @return array<string, mixed>
     */
    public function summary(Carbon $from, Carbon $to): array
    {
        $events = fn (AuthEventType $type): Builder => AuthEvent::query()
            ->where('type', $type->value)
            ->whereBetween('occurred_at', [$from, $to]);

        $countBy = fn (Builder $query, string $column): array => $query->clone()
            ->selectRaw("{$column} as k, count(*) as n")
            ->groupBy($column)
            ->pluck('n', 'k')
            ->map(fn ($n) => (int) $n)
            ->sortKeys()
            ->all();

        $succeeded = $events(AuthEventType::LoginSucceeded);
        $failed = $events(AuthEventType::LoginFailed);
        $requested = $events(AuthEventType::OtpRequested);

        // Unique users per sign-in method in the period (registration sign-ins included).
        $methods = ['otp_only' => 0, 'password_only' => 0, 'both' => 0];
        $succeeded->clone()
            ->whereNotNull('user_id')
            ->selectRaw('user_id, count(distinct method) as methods, min(method) as first_method')
            ->groupBy('user_id')
            ->get()
            ->each(function ($row) use (&$methods) {
                $key = (int) $row->methods > 1 ? 'both' : ($row->first_method === 'otp' ? 'otp_only' : 'password_only');
                $methods[$key]++;
            });

        $sms = SmsDelivery::query()->whereBetween('created_at', [$from, $to]);

        return [
            'period' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()],
            'logins' => [
                'succeeded' => $succeeded->count(),
                'succeeded_by_method' => $countBy($succeeded, 'method'),
                'succeeded_by_channel' => $countBy($succeeded, 'channel'),
                'failed' => $failed->count(),
                'failed_by_reason' => $countBy($failed, 'reason'),
                'failed_by_method' => $countBy($failed, 'method'),
                'unique_users' => array_sum($methods),
                'unique_users_by_method' => $methods,
            ],
            'otp' => [
                'requested' => $requested->count(),
                'resent' => $requested->clone()->get(['properties'])->filter(fn (AuthEvent $e) => ($e->properties['resend'] ?? false) === true)->count(),
                'not_delivered_unknown_number' => $requested->clone()->get(['properties'])->filter(fn (AuthEvent $e) => ($e->properties['delivered'] ?? true) === false)->count(),
                'throttled_by_reason' => $countBy($events(AuthEventType::OtpThrottled), 'reason'),
                'sent' => $sms->clone()->where('purpose', 'like', 'otp_%')->whereIn('status', [SmsDeliveryStatus::Sent->value, SmsDeliveryStatus::Delivered->value])->count(),
                'logged_by_test_adapter' => $sms->clone()->where('purpose', 'like', 'otp_%')->where('status', SmsDeliveryStatus::Logged->value)->count(),
                'delivered' => $sms->clone()->where('purpose', 'like', 'otp_%')->where('status', SmsDeliveryStatus::Delivered->value)->count(),
                'failed' => $sms->clone()->where('purpose', 'like', 'otp_%')->where('status', SmsDeliveryStatus::Failed->value)->count(),
                'verified' => $events(AuthEventType::OtpVerified)->count(),
                'verification_failed_by_reason' => $countBy($events(AuthEventType::OtpVerificationFailed), 'reason'),
                'expired' => $events(AuthEventType::OtpExpired)->count(),
            ],
            'sms' => [
                'by_provider_and_status' => $sms->clone()
                    ->selectRaw('provider, status, count(*) as n')
                    ->groupBy('provider', 'status')
                    ->orderBy('provider')->orderBy('status')
                    ->get()
                    ->map(fn ($row) => ['provider' => $row->provider, 'status' => $row->status instanceof SmsDeliveryStatus ? $row->status->value : $row->status, 'count' => (int) $row->n])
                    ->all(),
                'cost_by_currency' => $sms->clone()
                    ->whereNotNull('cost_amount')
                    ->selectRaw('cost_currency, sum(cost_amount) as total, count(*) as n')
                    ->groupBy('cost_currency')
                    ->get()
                    ->map(fn ($row) => ['currency' => $row->cost_currency, 'total' => round((float) $row->total, 6), 'messages' => (int) $row->n])
                    ->all(),
                'messages_without_reported_cost' => $sms->clone()->whereNull('cost_amount')->count(),
            ],
        ];
    }
}
