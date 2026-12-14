<?php

namespace App\Http\Controllers\Api\V1\Admin\Platform;

use App\Enums\AiAdjustmentPeriod;
use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Models\AiLimitProfile;
use App\Models\AiRequest;
use App\Models\AiUsageAdjustment;
use App\Models\User;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\AdminNotices;
use App\Services\Admin\SelfBenefit;
use App\Services\Ai\AiProviderHealth;
use App\Services\Ai\AiProviders;
use App\Services\Ai\AiUsage;
use App\Support\Api\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * AI management additions (Phase 16, docs/AI_MANAGEMENT.md): provider health from `ai_requests`, AI limits for complimentary
 * access, one advocate's usage history (counts per day, never message text) and usage adjustments. Providers, platform
 * settings, per-user limits and the usage report stay in the Phase 09 controllers.
 */
class AiManagementController extends Controller
{
    public function __construct(
        private readonly AiUsage $usage,
        private readonly AiProviders $providers,
        private readonly AdminAudit $audit,
        private readonly AdminNotices $notices,
    ) {}

    /** GET /api/v1/admin/ai/health?from=YYYY-MM-DD&to=YYYY-MM-DD */
    public function health(Request $request, AiProviderHealth $health): JsonResponse
    {
        [$from, $to, $range] = $this->range($request, max(1, (int) config('legalworkspace.platform.ai_health_days', 7)));

        return ApiResponse::success([
            'range' => ['from' => $range['from']->toDateString(), 'to' => $range['to']->toDateString(), 'timezone' => $this->timezone()],
            'thresholds' => ['degraded' => AiProviderHealth::DEGRADED, 'failing' => AiProviderHealth::FAILING, 'min_calls' => AiProviderHealth::MIN_CALLS],
            'providers' => $health->report($from, $to),
        ]);
    }

    /** GET /api/v1/admin/ai/complimentary-limits */
    public function complimentaryLimits(): JsonResponse
    {
        return ApiResponse::success($this->profilePayload($this->usage->complimentaryProfile()));
    }

    /** PUT /api/v1/admin/ai/complimentary-limits {enabled, daily_request_limit, monthly_request_limit, daily_token_limit, monthly_token_limit} */
    public function updateComplimentaryLimits(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'daily_request_limit' => ['present', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'monthly_request_limit' => ['present', 'nullable', 'integer', 'min:0', 'max:10000000'],
            'daily_token_limit' => ['present', 'nullable', 'integer', 'min:0', 'max:1000000000'],
            'monthly_token_limit' => ['present', 'nullable', 'integer', 'min:0', 'max:10000000000'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $profile = $this->usage->complimentaryProfile();
        $before = $profile->exists ? $this->profileValues($profile) : null;
        $profile->fill([...array_intersect_key($data, array_flip(['enabled', ...AiLimitProfile::LIMITS])), 'updated_by' => $request->user()->id])->save();

        $this->audit->record('ai.complimentary_limits', 'ai', ['type' => 'ai_limit_profile', 'uuid' => null],
            $before, $this->profileValues($profile), $data['reason'] ?? null);

        return ApiResponse::success($this->profilePayload($profile), __('admin_platform.ai.complimentary_limits_saved'));
    }

    /** GET /api/v1/admin/ai/users/{user}/usage?from=&to= — counts per day, limits, adjustments; never message text. */
    public function userUsage(Request $request, string $user): JsonResponse
    {
        $target = $this->advocate($user);
        [$from, $to, $range] = $this->range($request, 30);
        $tz = $this->timezone();

        $days = [];
        for ($day = $range['from']; $day->lte($range['to']); $day = $day->addDay()) {
            $days[$day->toDateString()] = ['date' => $day->toDateString(), 'requests' => 0, 'attempts' => 0, 'failed' => 0, 'total_tokens' => 0];
        }
        $rows = AiRequest::query()->where('user_id', $target->id)->whereIn('purpose', AiRequest::TURN_PURPOSES)
            ->whereBetween('created_at', [$from, $to])->select(['created_at', 'attempt', 'status', 'total_tokens'])->cursor();
        foreach ($rows as $row) {
            $date = CarbonImmutable::parse($row->created_at)->setTimezone($tz)->toDateString();
            if (isset($days[$date])) {
                $days[$date]['attempts']++;
                $days[$date]['requests'] += $row->attempt === 1 ? 1 : 0;
                $days[$date]['failed'] += $row->status === 'succeeded' ? 0 : 1;
                $days[$date]['total_tokens'] += (int) $row->total_tokens;
            }
        }

        $adjustments = AiUsageAdjustment::query()->with(['createdBy', 'cancelledBy'])->where('user_id', $target->id)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get();

        return ApiResponse::success([
            'user' => ['uuid' => $target->uuid, 'name' => $target->name, 'email' => $target->email],
            'range' => ['from' => $range['from']->toDateString(), 'to' => $range['to']->toDateString(), 'timezone' => $tz],
            'current' => $this->usage->summary($target),
            'pending' => $this->usage->pending($target),
            'by_day' => array_values($days),
            'adjustments' => $adjustments->map(fn (AiUsageAdjustment $a) => $this->adjustment($a))->all(),
        ]);
    }

    /** POST /api/v1/admin/ai/users/{user}/adjustments {period: day|month, extra_requests?, extra_tokens?, reason} */
    public function storeAdjustment(Request $request, string $user): JsonResponse
    {
        $target = $this->advocate($user);
        SelfBenefit::refuse($target, $request->user());
        $data = $request->validate([
            'period' => ['required', Rule::enum(AiAdjustmentPeriod::class)],
            'extra_requests' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'extra_tokens' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);
        $requests = (int) ($data['extra_requests'] ?? 0);
        $tokens = (int) ($data['extra_tokens'] ?? 0);
        if ($requests === 0 && $tokens === 0) {
            throw ValidationException::withMessages(['extra_requests' => __('admin_platform.ai.adjustment_empty')]);
        }
        $period = AiAdjustmentPeriod::from($data['period']);

        $adjustment = AiUsageAdjustment::query()->create([
            'user_id' => $target->id,
            'period' => $period,
            'period_key' => $this->usage->periodKeys()[$period->value],
            'extra_requests' => $requests,
            'extra_tokens' => $tokens,
            'reason' => trim($data['reason']),
            'created_by' => $request->user()->id,
        ]);
        $this->audit->record('ai.adjustment_added', 'ai', ['type' => 'ai_usage_adjustment', 'uuid' => $adjustment->uuid], null, [
            'user' => $target->uuid, 'period' => $period->value, 'period_key' => $adjustment->period_key,
            'extra_requests' => $requests, 'extra_tokens' => $tokens,
        ], $adjustment->reason);
        $this->notices->send($target, 'ai_usage.extra_'.$period->value, [], "ai-usage:adjustment:{$adjustment->uuid}", ['type' => 'ai_usage']);

        return ApiResponse::success($this->adjustment($adjustment->load('createdBy')), __('admin_platform.ai.adjustment_saved'), 201);
    }

    /** POST /api/v1/admin/ai/adjustments/{adjustment}/cancel {reason} — the row stays as history. */
    public function cancelAdjustment(Request $request, string $adjustment): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $row = AiUsageAdjustment::query()->with('user')->where('uuid', $adjustment)->whereNull('cancelled_at')->firstOrFail();
        $row->forceFill(['cancelled_at' => now(), 'cancelled_by' => $request->user()->id, 'cancel_reason' => trim($data['reason'])])->save();
        $this->audit->record('ai.adjustment_cancelled', 'ai', ['type' => 'ai_usage_adjustment', 'uuid' => $row->uuid],
            ['cancelled' => false], ['cancelled' => true, 'user' => $row->user?->uuid], $row->cancel_reason);

        return ApiResponse::success($this->adjustment($row->load(['createdBy', 'cancelledBy'])), __('admin_platform.ai.adjustment_cancelled'));
    }

    /** @return array<string, mixed> */
    private function adjustment(AiUsageAdjustment $a): array
    {
        $person = fn (?User $u) => $u === null ? null : ['uuid' => $u->uuid, 'name' => $u->name];
        $keys = $this->usage->periodKeys();

        return [
            'uuid' => $a->uuid,
            'period' => $a->period->value,
            'period_key' => $a->period_key,
            'in_force' => $a->cancelled_at === null && $a->period_key === $keys[$a->period->value],
            'extra_requests' => $a->extra_requests,
            'extra_tokens' => $a->extra_tokens,
            'reason' => $a->reason,
            'created_by' => $person($a->createdBy),
            'created_at' => $a->created_at?->toIso8601String(),
            'cancelled_at' => $a->cancelled_at?->toIso8601String(),
            'cancelled_by' => $person($a->cancelledBy),
            'cancel_reason' => $a->cancel_reason,
        ];
    }

    /** @return array<string, int|bool|null> */
    private function profileValues(AiLimitProfile $profile): array
    {
        $values = ['enabled' => (bool) $profile->enabled];
        foreach (AiLimitProfile::LIMITS as $field) {
            $values[$field] = $profile->{$field};
        }

        return $values;
    }

    /** @return array<string, mixed> */
    private function profilePayload(AiLimitProfile $profile): array
    {
        $platform = $this->providers->platform();
        $defaults = [];
        foreach (AiLimitProfile::LIMITS as $field) {
            $defaults[$field] = $platform->{$field};
        }

        return [
            ...$this->profileValues($profile),
            'saved' => $profile->exists,
            'platform_defaults' => $defaults,
            'updated_at' => $profile->updated_at?->toIso8601String(),
        ];
    }

    private function advocate(string $uuid): User
    {
        return User::query()->role(PlatformRole::Advocate->value)->where('uuid', $uuid)->firstOrFail();
    }

    private function timezone(): string
    {
        return (string) config('legalworkspace.ai.timezone', 'UTC');
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: array{from: CarbonImmutable, to: CarbonImmutable}}
     */
    private function range(Request $request, int $defaultDays): array
    {
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $tz = $this->timezone();
        $today = CarbonImmutable::now($tz)->startOfDay();
        $to = $request->filled('to') ? CarbonImmutable::createFromFormat('!Y-m-d', $request->query('to'), $tz) : $today;
        $from = $request->filled('from') ? CarbonImmutable::createFromFormat('!Y-m-d', $request->query('from'), $tz) : $to->subDays($defaultDays - 1);
        if ($from->diffInDays($to) > 366) {
            $from = $to->subDays(366);
        }

        return [$from->utc(), $to->addDay()->utc()->subSecond(), ['from' => $from, 'to' => $to]];
    }
}
