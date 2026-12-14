<?php

namespace App\Http\Controllers\Api\V1\Admin\Platform;

use App\Enums\FeatureOverrideScope;
use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Models\FeatureOverride;
use App\Models\FeatureSetting;
use App\Models\FeatureSettingChange;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Admin\SelfBenefit;
use App\Services\Features\FeatureControl;
use App\Services\Features\FeatureGate;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Feature control (Phase 16, D5; docs/FEATURE_CONTROL.md): global state per feature, overrides for a user / role / plan,
 * history and an effective-state preview for one account. Account-level data only.
 */
class FeatureControlController extends Controller
{
    public function __construct(
        private readonly FeatureGate $gate,
        private readonly FeatureControl $control,
    ) {}

    /** GET /api/v1/admin/features */
    public function index(): JsonResponse
    {
        $now = now();
        $counts = FeatureOverride::query()
            ->selectRaw('feature_key, scope, COUNT(*) as total, SUM(CASE WHEN expires_at IS NULL OR expires_at > ? THEN 1 ELSE 0 END) as active', [$now])
            ->groupBy('feature_key', 'scope')->get()->groupBy('feature_key');
        $settings = FeatureSetting::query()->with('updatedBy')->get()->keyBy('feature_key');

        return ApiResponse::success([
            'features' => array_map(fn (string $key) => $this->feature($key, $settings->get($key), $counts->get($key)), $this->gate->keys()),
            'precedence' => ['global', 'user', 'role', 'plan', 'verification'],
        ]);
    }

    /** PATCH /api/v1/admin/features/{feature} {enabled?: bool|null, requires_verification?: bool, reason} */
    public function update(Request $request, string $feature): JsonResponse
    {
        $this->controllable($feature);
        $data = $request->validate([
            'enabled' => ['sometimes', 'nullable', 'boolean'],
            'requires_verification' => ['sometimes', 'boolean'],
            // Phase 18 (D8): beta list mode and coming-soon labels.
            'beta' => ['sometimes', 'boolean'],
            'coming_soon_en' => ['sometimes', 'nullable', 'string', 'max:120'],
            'coming_soon_hi' => ['sometimes', 'nullable', 'string', 'max:120'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);
        $fields = ['enabled', 'requires_verification', 'beta', 'coming_soon_en', 'coming_soon_hi'];
        $changes = array_intersect_key($data, array_flip($fields));
        if ($changes === []) {
            throw ValidationException::withMessages(['enabled' => __('admin_platform.features.nothing_to_change')]);
        }

        $this->control->updateSetting($feature, $changes, trim($data['reason']), $request->user());
        $setting = FeatureSetting::query()->with('updatedBy')->where('feature_key', $feature)->first();
        $counts = FeatureOverride::query()->where('feature_key', $feature)
            ->selectRaw('feature_key, scope, COUNT(*) as total, SUM(CASE WHEN expires_at IS NULL OR expires_at > ? THEN 1 ELSE 0 END) as active', [now()])
            ->groupBy('feature_key', 'scope')->get();

        return ApiResponse::success($this->feature($feature, $setting, $counts), __('admin_platform.features.saved'));
    }

    /** GET /api/v1/admin/features/{feature}/overrides?scope=&active=1&page= */
    public function overrides(Request $request, string $feature): JsonResponse
    {
        $this->known($feature);
        $request->validate([
            'scope' => ['nullable', Rule::enum(FeatureOverrideScope::class)],
            'active' => ['nullable', 'boolean'],
        ]);
        $page = FeatureOverride::query()->with(['targetUser.roles', 'targetPlan', 'createdBy'])
            ->where('feature_key', $feature)
            ->when($request->filled('scope'), fn ($q) => $q->where('scope', $request->query('scope')))
            ->when($request->boolean('active'), fn ($q) => $q->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now())))
            ->orderBy('scope')->orderByDesc('updated_at')->orderByDesc('id')
            ->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (FeatureOverride $o) => $this->override($o)));
    }

    /** POST /api/v1/admin/features/{feature}/overrides {scope, target, enabled, reason, expires_at?} */
    public function storeOverride(Request $request, string $feature): JsonResponse
    {
        $this->controllable($feature);
        $data = $request->validate([
            'scope' => ['required', Rule::enum(FeatureOverrideScope::class)],
            'target' => ['required', 'string', 'max:64'],
            'enabled' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);
        $scope = FeatureOverrideScope::from($data['scope']);
        $target = $this->target($scope, $data['target']);
        if ($target instanceof User) {
            SelfBenefit::refuse($target, $request->user());
        }
        $expires = isset($data['expires_at']) ? CarbonImmutable::parse($data['expires_at']) : null;

        $override = $this->control->putOverride($feature, $scope, $target, (bool) $data['enabled'], trim($data['reason']), $expires, $request->user());

        return ApiResponse::success($this->override($override->load(['targetUser.roles', 'targetPlan', 'createdBy'])), __('admin_platform.features.override_saved'), 201);
    }

    /** DELETE /api/v1/admin/features/overrides/{override} {reason} */
    public function destroyOverride(Request $request, string $override): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $row = FeatureOverride::query()->with(['targetUser', 'targetPlan'])->where('uuid', $override)->firstOrFail();
        $this->control->removeOverride($row, trim($data['reason']), $request->user());

        return ApiResponse::success(null, __('admin_platform.features.override_removed'));
    }

    /** GET /api/v1/admin/features/history?feature=&page= */
    public function history(Request $request): JsonResponse
    {
        $request->validate(['feature' => ['nullable', Rule::in($this->gate->keys())]]);
        $page = FeatureSettingChange::query()->with('changedBy')
            ->when($request->filled('feature'), fn ($q) => $q->where('feature_key', $request->query('feature')))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (FeatureSettingChange $c) => [
            'uuid' => $c->uuid,
            'feature' => $c->feature_key,
            'change' => $c->change->value,
            'scope' => $c->scope,
            'before' => $c->before,
            'after' => $c->after,
            'reason' => $c->reason,
            'admin' => $c->changedBy === null ? null : ['uuid' => $c->changedBy->uuid, 'name' => $c->changedBy->name],
            'created_at' => $c->created_at?->toIso8601String(),
        ]));
    }

    /** GET /api/v1/admin/features/preview?user=<uuid> — every feature as this account sees it, with the deciding source. */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate(['user' => ['required', 'uuid']]);
        $user = User::query()->with(['roles', 'advocateProfile'])->where('uuid', $data['user'])->firstOrFail();

        $features = [];
        foreach ($this->gate->forUser($user) as $key => $state) {
            $features[] = ['key' => $key, 'name' => __("admin_platform.features.names.{$key}"), ...$state];
        }

        return ApiResponse::success([
            'user' => ['uuid' => $user->uuid, 'name' => $user->name, 'roles' => $user->getRoleNames()->values()->all()],
            'features' => $features,
        ]);
    }

    /** @return array<string, mixed> */
    private function feature(string $key, ?FeatureSetting $setting, mixed $counts): array
    {
        $byScope = [];
        foreach (FeatureOverrideScope::cases() as $scope) {
            $row = collect($counts ?? [])->firstWhere('scope', $scope->value);
            $byScope[$scope->value] = ['total' => (int) ($row->total ?? 0), 'active' => (int) ($row->active ?? 0)];
        }
        $saved = $this->gate->setting($key);

        return [
            'key' => $key,
            'name' => __("admin_platform.features.names.{$key}"),
            'controllable' => $this->gate->controllable($key),
            'env_default' => $this->gate->envDefault($key),
            'setting' => $saved['enabled'],
            'enabled' => $this->gate->globallyEnabled($key),
            'source' => $saved['enabled'] === null ? 'default' : 'global',
            'requires_verification' => $saved['requires_verification'],
            'beta' => $saved['beta'],
            'coming_soon_en' => $saved['coming_soon_en'],
            'coming_soon_hi' => $saved['coming_soon_hi'],
            'overrides' => $byScope,
            'updated_at' => $setting?->updated_at?->toIso8601String(),
            'updated_by' => $setting?->updatedBy === null ? null : ['uuid' => $setting->updatedBy->uuid, 'name' => $setting->updatedBy->name],
        ];
    }

    /** @return array<string, mixed> */
    private function override(FeatureOverride $o): array
    {
        $target = match ($o->scope) {
            FeatureOverrideScope::User => $o->targetUser === null ? null : [
                'type' => 'user', 'uuid' => $o->targetUser->uuid, 'name' => $o->targetUser->name, 'email' => $o->targetUser->email,
                'roles' => $o->targetUser->getRoleNames()->values()->all(),
            ],
            FeatureOverrideScope::Role => ['type' => 'role', 'role' => $o->target_role],
            FeatureOverrideScope::Plan => $o->targetPlan === null ? null : [
                'type' => 'plan', 'uuid' => $o->targetPlan->uuid, 'code' => $o->targetPlan->code, 'name' => $o->targetPlan->localizedName(),
            ],
        };

        return [
            'uuid' => $o->uuid,
            'feature' => $o->feature_key,
            'scope' => $o->scope->value,
            'target' => $target,
            'enabled' => $o->enabled,
            'active' => $o->isActive(),
            'reason' => $o->reason,
            'expires_at' => $o->expires_at?->toIso8601String(),
            'created_by' => $o->createdBy === null ? null : ['uuid' => $o->createdBy->uuid, 'name' => $o->createdBy->name],
            'created_at' => $o->created_at?->toIso8601String(),
            'updated_at' => $o->updated_at?->toIso8601String(),
        ];
    }

    private function target(FeatureOverrideScope $scope, string $value): User|SubscriptionPlan|string
    {
        $target = match ($scope) {
            FeatureOverrideScope::User => User::query()->where('uuid', $value)
                ->role([PlatformRole::Advocate->value, PlatformRole::Client->value])->first(),
            FeatureOverrideScope::Role => in_array($value, [PlatformRole::Advocate->value, PlatformRole::Client->value], true) ? $value : null,
            FeatureOverrideScope::Plan => SubscriptionPlan::query()->where('uuid', $value)->first(),
        };
        if ($target === null) {
            throw ValidationException::withMessages(['target' => __('admin_platform.features.target_invalid')]);
        }

        return $target;
    }

    private function known(string $feature): void
    {
        abort_unless($this->gate->exists($feature), 404);
    }

    private function controllable(string $feature): void
    {
        $this->known($feature);
        if (! $this->gate->controllable($feature)) {
            abort(ApiResponse::error(__('admin_platform.features.not_controllable'), 'feature_not_controllable', 422, null, [], ['feature' => $feature]));
        }
    }
}
