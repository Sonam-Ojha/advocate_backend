<?php

namespace App\Services\Ai;

use App\Enums\AiAdjustmentPeriod;
use App\Enums\PlanLimit;
use App\Models\AiLimitProfile;
use App\Models\AiRequest;
use App\Models\AiUsageAdjustment;
use App\Models\AiUsageReservation;
use App\Models\AiUserSetting;
use App\Models\User;
use App\Services\Billing\SubscriptionAccess;
use App\Support\Api\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;

/**
 * Per-user AI usage and limits (Phase 09). A request is one chat turn (the
 * first provider attempt; fallback attempts are not counted twice); tokens
 * add up every attempt. Days and months follow config('legalworkspace.ai.timezone').
 * Limits: the user's override (set by a Super Admin) or the platform default;
 * null = no limit, 0 = no requests. A subscription plan (Phase 11) can cap the
 * daily and monthly requests further: the lower number applies.
 *
 * Phase 16 (docs/AI_MANAGEMENT.md): advocates with complimentary access use the
 * `complimentary` limit profile when it is enabled (instead of the platform
 * default; a per-user override still wins); a Super Admin's adjustments add
 * extra requests / tokens to today's or this month's limit; and `reserve()`
 * checks the request limits and holds a slot atomically (per-user lock +
 * reservation row), so two simultaneous turns cannot both take the last one.
 */
class AiUsage
{
    public const LIMITS = ['daily_request_limit', 'monthly_request_limit', 'daily_token_limit', 'monthly_token_limit'];

    public function __construct(
        private readonly AiProviders $providers,
        private readonly SubscriptionAccess $access,
    ) {}

    public function userSettings(User $user): AiUserSetting
    {
        // Read once per web request (never memoized in a queue worker, whose request lives as long as the worker).
        $request = app()->bound('request') && (! app()->runningInConsole() || app()->runningUnitTests()) ? app('request') : null;
        $memo = $request?->attributes->get(AiUserSetting::MEMO, []) ?? [];
        if (isset($memo[$user->id])) {
            return $memo[$user->id];
        }
        $row = AiUserSetting::query()->firstOrNew(['user_id' => $user->id]);
        if ($request !== null) {
            $memo[$user->id] = $row;
            $request->attributes->set(AiUserSetting::MEMO, $memo);
        }

        return $row;
    }

    /** @return array<string, ?int> */
    public function limits(User $user, ?AiUserSetting $settings = null): array
    {
        $settings ??= $this->userSettings($user);
        $platform = $this->providers->platform();
        $state = $this->access->for($user);
        // Phase 16: the complimentary profile replaces the platform default (null there = no limit).
        $profile = $state?->isComplimentary() ? $this->complimentaryProfile() : null;
        $defaults = $profile !== null && $profile->enabled ? $profile : $platform;

        $limits = [];
        foreach (self::LIMITS as $field) {
            $limits[$field] = $settings->{$field} ?? $defaults->{$field};
        }

        // Phase 11: the plan's AI request limits, when the plan sets any.
        // Phase 17 D3: and the plan's monthly AI token limit.
        foreach (['daily_request_limit' => PlanLimit::AiDailyRequests, 'monthly_request_limit' => PlanLimit::AiMonthlyRequests,
            'monthly_token_limit' => PlanLimit::AiMonthlyTokens] as $field => $limit) {
            $cap = $state !== null && $state->enforced ? $state->limit($limit) : null;
            if ($cap !== null) {
                $limits[$field] = $limits[$field] === null ? $cap : min((int) $limits[$field], $cap);
            }
        }

        // Phase 16: extra requests / tokens for today or this month raise a limit that exists.
        $extra = $this->extra($user);
        foreach (['daily_request_limit' => ['day', 'requests'], 'monthly_request_limit' => ['month', 'requests'],
            'daily_token_limit' => ['day', 'tokens'], 'monthly_token_limit' => ['month', 'tokens']] as $field => [$period, $kind]) {
            if ($limits[$field] !== null) {
                $limits[$field] = (int) $limits[$field] + $extra[$period][$kind];
            }
        }

        return $limits;
    }

    /** The saved complimentary limit profile, or an unsaved, disabled one. */
    public function complimentaryProfile(): AiLimitProfile
    {
        return AiLimitProfile::query()->where('profile', AiLimitProfile::COMPLIMENTARY)->first()
            ?? new AiLimitProfile(['profile' => AiLimitProfile::COMPLIMENTARY, 'enabled' => false]);
    }

    /**
     * The period keys an adjustment is filed under: `Y-m-d` (day) and `Y-m` (month) in the usage timezone.
     *
     * @return array{day: string, month: string}
     */
    public function periodKeys(?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now())->setTimezone((string) config('legalworkspace.ai.timezone', 'UTC'));

        return ['day' => $now->format('Y-m-d'), 'month' => $now->format('Y-m')];
    }

    /**
     * Extra requests and tokens of the adjustments in force now (not cancelled).
     *
     * @return array{day: array{requests: int, tokens: int}, month: array{requests: int, tokens: int}}
     */
    public function extra(User $user): array
    {
        $keys = $this->periodKeys();
        $rows = AiUsageAdjustment::query()->where('user_id', $user->id)->whereNull('cancelled_at')
            ->where(fn ($q) => $q->where(fn ($d) => $d->where('period', AiAdjustmentPeriod::Day->value)->where('period_key', $keys['day']))
                ->orWhere(fn ($m) => $m->where('period', AiAdjustmentPeriod::Month->value)->where('period_key', $keys['month'])))
            ->selectRaw('period, SUM(extra_requests) as requests, SUM(extra_tokens) as tokens')
            ->groupBy('period')->get()->keyBy('period');

        $extra = [];
        foreach (AiAdjustmentPeriod::cases() as $period) {
            $row = $rows->get($period->value);
            $extra[$period->value] = ['requests' => (int) ($row->requests ?? 0), 'tokens' => (int) ($row->tokens ?? 0)];
        }

        return $extra;
    }

    /** Turns that passed the limit check and have not finished yet. */
    public function pending(User $user): int
    {
        return AiUsageReservation::query()->where('user_id', $user->id)->where('expires_at', '>', now())->count();
    }

    /**
     * Checks the limits counting the turns still in progress and holds one request slot, under a per-user lock so the
     * check and the reservation are one step (two simultaneous turns cannot both take the last slot). Refuses with 429
     * `ai_limit_reached`, or 429 `ai_busy` when the lock cannot be had in time. Release with `release()`.
     */
    public function reserve(User $user): AiUsageReservation
    {
        $wait = max(0, (int) config('legalworkspace.platform.ai_lock_wait_seconds', 5));
        try {
            return Cache::lock('legalworkspace:ai-usage:'.$user->id, 30)->block($wait, function () use ($user) {
                AiUsageReservation::query()->where('user_id', $user->id)->where('expires_at', '<=', now())->delete();
                $this->ensureWithinLimits($user, $this->pending($user));

                return AiUsageReservation::query()->create([
                    'user_id' => $user->id,
                    'expires_at' => now()->addMinutes(max(1, (int) config('legalworkspace.platform.ai_reservation_minutes', 10))),
                    'created_at' => now(),
                ]);
            });
        } catch (LockTimeoutException) {
            throw new HttpResponseException(ApiResponse::error(__('admin_platform.ai.busy'), 'ai_busy', 429));
        }
    }

    public function release(?int $reservation): void
    {
        if ($reservation !== null) {
            AiUsageReservation::query()->whereKey($reservation)->delete();
        }
    }

    /** @return array{day_start: CarbonImmutable, month_start: CarbonImmutable, day_end: CarbonImmutable, month_end: CarbonImmutable} */
    public function windows(?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now())->setTimezone((string) config('legalworkspace.ai.timezone', 'UTC'));

        return [
            'day_start' => $now->startOfDay()->utc(),
            'day_end' => $now->startOfDay()->addDay()->utc(),
            'month_start' => $now->startOfMonth()->utc(),
            'month_end' => $now->startOfMonth()->addMonth()->utc(),
        ];
    }

    /** @return array{requests: int, tokens: int} */
    public function usedSince(User $user, CarbonImmutable $since): array
    {
        $base = AiRequest::query()
            ->where('user_id', $user->id)
            ->whereIn('purpose', AiRequest::TURN_PURPOSES)
            ->where('created_at', '>=', $since);

        return [
            'requests' => (clone $base)->where('attempt', 1)->count(),
            'tokens' => (int) (clone $base)->sum('total_tokens'),
        ];
    }

    /**
     * Usage against limits, for the chat screen and the admin portal.
     *
     * @return array<string, mixed>
     */
    public function summary(User $user): array
    {
        $windows = $this->windows();
        $limits = $this->limits($user);
        $day = $this->usedSince($user, $windows['day_start']);
        $month = $this->usedSince($user, $windows['month_start']);
        $extra = $this->extra($user);
        $left = fn (?int $limit, int $used) => $limit === null ? null : max(0, $limit - $used);

        return [
            'daily' => [
                'requests' => $day['requests'],
                'request_limit' => $limits['daily_request_limit'],
                'tokens' => $day['tokens'],
                'token_limit' => $limits['daily_token_limit'],
                'remaining_requests' => $left($limits['daily_request_limit'], $day['requests']),
                'remaining_tokens' => $left($limits['daily_token_limit'], $day['tokens']),
                'extra_requests' => $extra['day']['requests'],
                'extra_tokens' => $extra['day']['tokens'],
                'resets_at' => $windows['day_end']->toIso8601String(),
            ],
            'monthly' => [
                'requests' => $month['requests'],
                'request_limit' => $limits['monthly_request_limit'],
                'tokens' => $month['tokens'],
                'token_limit' => $limits['monthly_token_limit'],
                'remaining_requests' => $left($limits['monthly_request_limit'], $month['requests']),
                'remaining_tokens' => $left($limits['monthly_token_limit'], $month['tokens']),
                'extra_requests' => $extra['month']['requests'],
                'extra_tokens' => $extra['month']['tokens'],
                'resets_at' => $windows['month_end']->toIso8601String(),
            ],
        ];
    }

    /**
     * The first limit the user has reached, or null.
     *
     * @param  int  $pending  turns already holding a request slot (reserve())
     */
    public function reachedLimit(User $user, int $pending = 0): ?array
    {
        $summary = $this->summary($user);
        foreach (['daily', 'monthly'] as $period) {
            $p = $summary[$period];
            if ($p['request_limit'] !== null && $p['request_limit'] <= $p['requests'] + $pending) {
                return ['limit' => $period.'_requests', 'resets_at' => $p['resets_at']];
            }
            if ($p['token_limit'] !== null && $p['tokens'] >= $p['token_limit']) {
                return ['limit' => $period.'_tokens', 'resets_at' => $p['resets_at']];
            }
        }

        return null;
    }

    /** Stops the request with 429 ai_limit_reached when a limit is used up. */
    public function ensureWithinLimits(User $user, int $pending = 0): void
    {
        $reached = $this->reachedLimit($user, $pending);
        if ($reached !== null) {
            throw new HttpResponseException(ApiResponse::error(
                __('ai.limit_reached'), 'ai_limit_reached', 429, null, [], $reached,
            ));
        }
    }
}
