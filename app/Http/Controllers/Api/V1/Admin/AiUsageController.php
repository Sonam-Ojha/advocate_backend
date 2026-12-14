<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\AiProviderKey;
use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Models\AiRequest;
use App\Models\AiUserSetting;
use App\Models\User;
use App\Services\Ai\AiUsage;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * AI usage for Super Admins (Phase 09): totals, provider-wise and day-wise
 * figures, user-wise requests and tokens, and per-user limits. Counts and
 * account-level data only: conversation text is never returned.
 */
class AiUsageController extends Controller
{
    public function __construct(private readonly AiUsage $usage) {}

    /** GET /api/v1/admin/ai/usage?from=YYYY-MM-DD&to=YYYY-MM-DD */
    public function summary(Request $request): JsonResponse
    {
        [$from, $to, $range] = $this->range($request);
        $chat = fn () => AiRequest::query()->whereIn('purpose', AiRequest::TURN_PURPOSES)->whereBetween('created_at', [$from, $to]);

        $totals = $chat()->selectRaw(
            'COUNT(*) as attempts, SUM(CASE WHEN attempt = 1 THEN 1 ELSE 0 END) as requests, '
            .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as succeeded, SUM(CASE WHEN status <> ? THEN 1 ELSE 0 END) as failed, '
            .'SUM(CASE WHEN attempt > 1 THEN 1 ELSE 0 END) as fallback_attempts, '
            .'SUM(input_tokens) as input_tokens, SUM(output_tokens) as output_tokens, SUM(total_tokens) as total_tokens, '
            .'SUM(cost) as cost, COUNT(DISTINCT user_id) as users',
            ['succeeded', 'succeeded'],
        )->first();

        $byProvider = $chat()->selectRaw(
            'provider, COUNT(*) as attempts, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as succeeded, '
            .'SUM(CASE WHEN status <> ? THEN 1 ELSE 0 END) as failed, SUM(input_tokens) as input_tokens, '
            .'SUM(output_tokens) as output_tokens, SUM(total_tokens) as total_tokens, SUM(cost) as cost, '
            .'SUM(CASE WHEN cost_source = ? THEN 1 ELSE 0 END) as estimated, SUM(CASE WHEN cost_source = ? THEN 1 ELSE 0 END) as local_runs, '
            .'AVG(CASE WHEN status = ? THEN latency_ms END) as avg_latency_ms',
            ['succeeded', 'succeeded', 'estimate', 'local', 'succeeded'],
        )->groupBy('provider')->orderByDesc('attempts')->get()->map(fn ($row) => [
            'provider' => $row->provider,
            'label' => AiProviderKey::tryFrom($row->provider)?->label() ?? $row->provider,
            'attempts' => (int) $row->attempts,
            'succeeded' => (int) $row->succeeded,
            'failed' => (int) $row->failed,
            'input_tokens' => (int) $row->input_tokens,
            'output_tokens' => (int) $row->output_tokens,
            'total_tokens' => (int) $row->total_tokens,
            'cost' => $row->cost !== null ? round((float) $row->cost, 6) : null,
            'cost_source' => match (true) {
                (int) $row->local_runs > 0 && (int) $row->estimated === 0 => 'local',
                (int) $row->estimated > 0 => 'estimate',
                default => null,
            },
            'avg_latency_ms' => $row->avg_latency_ms !== null ? (int) round((float) $row->avg_latency_ms) : null,
        ])->values()->all();

        $errors = $chat()->whereNotNull('error_code')->selectRaw('error_code, COUNT(*) as total')
            ->groupBy('error_code')->orderByDesc('total')->get()
            ->map(fn ($row) => ['error_code' => $row->error_code, 'total' => (int) $row->total])->all();

        // Day-wise series in the usage timezone.
        $tz = (string) config('legalworkspace.ai.timezone', 'UTC');
        $days = [];
        for ($day = $range['from']; $day->lte($range['to']); $day = $day->addDay()) {
            $days[$day->toDateString()] = ['date' => $day->toDateString(), 'requests' => 0, 'total_tokens' => 0];
        }
        foreach ($chat()->select(['created_at', 'attempt', 'total_tokens'])->cursor() as $row) {
            $date = CarbonImmutable::parse($row->created_at)->setTimezone($tz)->toDateString();
            if (isset($days[$date])) {
                $days[$date]['requests'] += $row->attempt === 1 ? 1 : 0;
                $days[$date]['total_tokens'] += $row->total_tokens;
            }
        }

        $byPurpose = AiRequest::query()->whereBetween('created_at', [$from, $to])
            ->selectRaw('purpose, SUM(CASE WHEN attempt = 1 THEN 1 ELSE 0 END) as requests, SUM(total_tokens) as total_tokens')
            ->groupBy('purpose')->orderBy('purpose')->get()
            ->map(fn ($row) => ['purpose' => $row->purpose, 'requests' => (int) $row->requests, 'total_tokens' => (int) $row->total_tokens])->all();

        return ApiResponse::success([
            'range' => ['from' => $range['from']->toDateString(), 'to' => $range['to']->toDateString(), 'timezone' => $tz],
            'totals' => [
                'requests' => (int) $totals->requests,
                'attempts' => (int) $totals->attempts,
                'succeeded' => (int) $totals->succeeded,
                'failed' => (int) $totals->failed,
                'fallback_attempts' => (int) $totals->fallback_attempts,
                'input_tokens' => (int) $totals->input_tokens,
                'output_tokens' => (int) $totals->output_tokens,
                'total_tokens' => (int) $totals->total_tokens,
                'cost' => $totals->cost !== null ? round((float) $totals->cost, 6) : null,
                'currency' => 'USD',
                'users' => (int) $totals->users,
            ],
            'by_provider' => $byProvider,
            'errors' => $errors,
            'by_day' => array_values($days),
            'by_purpose' => $byPurpose,
        ]);
    }

    /** GET /api/v1/admin/ai/usage/users?from=&to=&search=&page= — advocates with their usage and limits. */
    public function users(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $search = trim((string) $request->query('search', ''));

        $usage = AiRequest::query()
            ->whereIn('purpose', AiRequest::TURN_PURPOSES)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('user_id, SUM(CASE WHEN attempt = 1 THEN 1 ELSE 0 END) as requests, SUM(total_tokens) as total_tokens, SUM(cost) as cost, MAX(created_at) as last_used_at')
            ->groupBy('user_id');

        $page = User::query()
            ->role(PlatformRole::Advocate->value)
            ->leftJoinSub($usage, 'usage', 'usage.user_id', '=', 'users.id')
            ->when($search !== '', function (Builder $q) use ($search) {
                $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
                $q->where(fn (Builder $w) => $w->whereRaw('LOWER(users.name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(users.email) LIKE ?', [$like])
                    ->orWhere('users.phone', 'like', $like));
            })
            ->select(['users.*', 'usage.requests', 'usage.total_tokens', 'usage.cost', 'usage.last_used_at'])
            ->orderByRaw('COALESCE(usage.total_tokens, 0) DESC')
            ->orderBy('users.name')
            ->paginate(Paginated::perPage($request));

        $settings = AiUserSetting::query()->whereIn('user_id', collect($page->items())->pluck('id'))->get()->keyBy('user_id');

        return ApiResponse::success(Paginated::make($page, fn (User $user) => $this->userPayload($user, $settings->get($user->id))));
    }

    /** PUT /api/v1/admin/ai/users/{user}/limits — overrides; null = platform default. */
    public function updateLimits(Request $request, string $user): JsonResponse
    {
        $target = User::query()->role(PlatformRole::Advocate->value)->where('uuid', $user)->firstOrFail();
        $data = $request->validate([
            'daily_request_limit' => ['present', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'monthly_request_limit' => ['present', 'nullable', 'integer', 'min:0', 'max:10000000'],
            'daily_token_limit' => ['present', 'nullable', 'integer', 'min:0', 'max:1000000000'],
            'monthly_token_limit' => ['present', 'nullable', 'integer', 'min:0', 'max:10000000000'],
        ]);

        $settings = $this->usage->userSettings($target);
        $settings->fill($data)->save();

        return ApiResponse::success($this->userPayload($target, $settings), __('ai.limits_saved'));
    }

    /** @return array<string, mixed> */
    private function userPayload(User $user, ?AiUserSetting $settings): array
    {
        // Usage columns exist only when the list query joined them.
        $usage = $user->getAttributes();
        $overrides = [];
        foreach (AiUsage::LIMITS as $field) {
            $overrides[$field] = $settings?->{$field};
        }

        return [
            'user' => ['uuid' => $user->uuid, 'name' => $user->name, 'email' => $user->email, 'phone' => $user->phone],
            'requests' => (int) ($usage['requests'] ?? 0),
            'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
            'cost' => isset($usage['cost']) ? round((float) $usage['cost'], 6) : null,
            'last_used_at' => isset($usage['last_used_at']) ? CarbonImmutable::parse($usage['last_used_at'])->toIso8601String() : null,
            'limit_overrides' => $overrides,
            'limits' => $this->usage->limits($user, $settings ?? new AiUserSetting),
            'external_consent_at' => $settings?->external_consent_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: array{from: CarbonImmutable, to: CarbonImmutable}}
     */
    private function range(Request $request): array
    {
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $tz = (string) config('legalworkspace.ai.timezone', 'UTC');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $to = $request->filled('to') ? CarbonImmutable::createFromFormat('Y-m-d', $request->query('to'), $tz)->startOfDay() : $today;
        $from = $request->filled('from') ? CarbonImmutable::createFromFormat('Y-m-d', $request->query('from'), $tz)->startOfDay() : $to->subDays(29);
        if ($from->diffInDays($to) > 366) {
            $from = $to->subDays(366);
        }

        return [$from->utc(), $to->addDay()->utc()->subSecond(), ['from' => $from, 'to' => $to]];
    }
}
