<?php

namespace App\Services\Platform;

use App\Enums\PlatformRole;
use App\Models\AppSetting;
use App\Models\User;
use App\Support\RateLimits;
use App\Support\UploadLimits;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Remote application settings (Phase 18, docs/PHASE_18_PLAN.md D3–D6; docs/REMOTE_CONFIGURATION.md). The only reader and writer
 * of `app_settings`. Every key is declared in REGISTRY (group, type, default from config / .env). Values are cached under a version
 * key that every change replaces, so a change applies on the next request in every process. **Fallback:** if the cache or the
 * database cannot be read, the defaults are used and the request goes on (a broken settings store never takes the platform down,
 * and never turns maintenance on by itself). Never holds secrets (credentials are integrations, D10).
 *
 * Phase 19 (docs/PHASE_19_PLAN.md D5, D6; docs/SYSTEM_OPERATIONS.md): an `int` type with bounds and the system groups
 * `rate_limits` (App\Support\RateLimits), `uploads` (App\Support\UploadLimits), `security` (thresholds read by the security
 * alerts) and `backups`. They are edited only through `admin/system/settings/{group}` (module `system`), never through the Phase 18
 * `admin/app-settings` endpoint, which accepts GROUPS only.
 */
class AppSettings
{
    public const GROUPS = ['maintenance', 'versions', 'registration', 'support'];

    /** Phase 19: groups of the `system` console module. */
    public const SYSTEM_GROUPS = ['rate_limits', 'uploads', 'security', 'backups'];

    /** Phase 19: security thresholds (field => [default, min, max]); defaults may be overridden by config('legalworkspace.security.*'). */
    public const SECURITY = [
        'new_device_days' => [90, 7, 365],
        'failed_account_threshold' => [10, 3, 100],
        'failed_window_minutes' => [15, 5, 1440],
        'failed_network_threshold' => [30, 5, 1000],
        'two_factor_failure_threshold' => [5, 3, 50],
    ];

    public const PLATFORMS = ['android', 'ios'];

    /** key => [type, max length or null | int bounds [min, max]]; defaults in default(). Rate limits, uploads, security: registry(). */
    private const REGISTRY = [
        'maintenance.enabled' => ['bool', null],
        'maintenance.message_en' => ['text', 500],
        'maintenance.message_hi' => ['text', 500],
        'maintenance.ends_at' => ['datetime', null],
        'versions.android_minimum' => ['version', null],
        'versions.android_latest' => ['version', null],
        'versions.android_store_url' => ['url', 500],
        'versions.ios_minimum' => ['version', null],
        'versions.ios_latest' => ['version', null],
        'versions.ios_store_url' => ['url', 500],
        'versions.message_en' => ['text', 300],
        'versions.message_hi' => ['text', 300],
        'registration.advocates' => ['bool', null],
        'registration.clients' => ['bool', null],
        'support.email' => ['email', 190],
        'support.phone' => ['phone', 20],
        'support.whatsapp' => ['phone', 20],
        'support.hours_en' => ['text', 200],
        'support.hours_hi' => ['text', 200],
        'backups.enabled' => ['bool', null],
        'backups.hour' => ['int', [0, 23]],
        'backups.retention_days' => ['int', [1, 365]],
        'backups.include_files' => ['bool', null],
    ];

    /** Changes that need re-authentication (D11), as key => the value that triggers it (null = any change). */
    public const CRITICAL = [
        'maintenance.enabled' => null,
        'versions.android_minimum' => null,
        'versions.ios_minimum' => null,
        'registration.advocates' => false,
        'registration.clients' => false,
        // Phase 19: switching the daily backups off. Rate limits marked critical in RateLimits::LIMITS: any change.
        'backups.enabled' => false,
        // Any change of the retention (a lower value removes older backup files at the next run).
        'backups.retention_days' => null,
    ];

    private const VERSION_KEY = 'legalworkspace:app-settings:version';

    private const DATA_KEY = 'legalworkspace:app-settings:data:';

    private const TTL_SECONDS = 600;

    /** @var array{version: string, data: array<string, mixed>}|null */
    private static ?array $memo = null;

    /** @var array<string, array{0: string, 1: mixed}>|null */
    private static ?array $registry = null;

    /** @return list<string> */
    public function keys(?string $group = null): array
    {
        return array_values(array_filter(array_keys(self::registry()), fn (string $k) => $group === null || str_starts_with($k, $group.'.')));
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    private static function registry(): array
    {
        if (self::$registry === null) {
            $registry = self::REGISTRY;
            foreach (RateLimits::LIMITS as $field => $limit) {
                $registry['rate_limits.'.$field] = ['int', $limit[1]];
            }
            foreach (UploadLimits::KINDS as $kind) {
                $registry['uploads.'.$kind] = ['int', [UploadLimits::MIN_MB, UploadLimits::MAX_MB]];
            }
            foreach (self::SECURITY as $field => [, $min, $max]) {
                $registry['security.'.$field] = ['int', [$min, $max]];
            }
            self::$registry = $registry;
        }

        return self::$registry;
    }

    public function default(string $key): mixed
    {
        return match ($key) {
            'maintenance.enabled' => false,
            'registration.advocates' => (bool) config('legalworkspace.auth.advocate_self_registration', true),
            'registration.clients' => (bool) config('legalworkspace.auth.client_self_registration', true),
            'support.email' => config('legalworkspace.branding.support_email'),
            'backups.enabled' => (bool) config('legalworkspace.system.backups.enabled', true),
            'backups.hour' => (int) config('legalworkspace.system.backups.hour', 2),
            'backups.retention_days' => (int) config('legalworkspace.system.backups.retention_days', 14),
            'backups.include_files' => (bool) config('legalworkspace.system.backups.include_files', false),
            default => match (true) {
                str_starts_with($key, 'rate_limits.') => RateLimits::default(Str::after($key, '.')),
                str_starts_with($key, 'uploads.') && in_array(Str::after($key, '.'), UploadLimits::KINDS, true) => UploadLimits::default(Str::after($key, '.')),
                str_starts_with($key, 'security.') && isset(self::SECURITY[Str::after($key, '.')]) => (int) config('legalworkspace.security.'.Str::after($key, '.'), self::SECURITY[Str::after($key, '.')][0]),
                default => null,
            },
        };
    }

    /** The stored value of $key, or null when it was never set (Phase 19: limits apply their own default and bounds). */
    public function storedValue(string $key): mixed
    {
        return $this->stored()[$key] ?? null;
    }

    public function get(string $key): mixed
    {
        $data = $this->stored();

        return array_key_exists($key, $data) ? $data[$key] : $this->default($key);
    }

    /** @return array<string, mixed> field => value */
    public function group(string $group): array
    {
        $out = [];
        foreach ($this->keys($group) as $key) {
            $out[Str::after($key, '.')] = $this->get($key);
        }

        return $out;
    }

    public function maintenanceOn(): bool
    {
        return (bool) $this->get('maintenance.enabled');
    }

    public function maintenanceMessage(?string $locale = null): string
    {
        $locale ??= app()->getLocale();
        $text = $locale === 'hi' ? ($this->get('maintenance.message_hi') ?: $this->get('maintenance.message_en')) : $this->get('maintenance.message_en');

        return is_string($text) && $text !== '' ? $text : __('platform.maintenance_default');
    }

    /** @return array{minimum: ?string, latest: ?string, store_url: ?string} */
    public function versionPolicy(string $platform): array
    {
        return [
            'minimum' => $this->get("versions.{$platform}_minimum"),
            'latest' => $this->get("versions.{$platform}_latest"),
            'store_url' => $this->get("versions.{$platform}_store_url"),
        ];
    }

    public function updateMessage(?string $locale = null): string
    {
        $locale ??= app()->getLocale();
        $text = $locale === 'hi' ? ($this->get('versions.message_hi') ?: $this->get('versions.message_en')) : $this->get('versions.message_en');

        return is_string($text) && $text !== '' ? $text : __('platform.update_required');
    }

    public function registrationOpen(PlatformRole $role): bool
    {
        return match ($role) {
            PlatformRole::Advocate => (bool) $this->get('registration.advocates'),
            PlatformRole::Client => (bool) $this->get('registration.clients'),
            default => false,
        };
    }

    /** `GET /config` → `app` (no secrets; both languages so the app can switch without a new request). */
    public function publicPayload(): array
    {
        $versions = [];
        foreach (self::PLATFORMS as $platform) {
            $versions[$platform] = $this->versionPolicy($platform);
        }

        return [
            'maintenance' => [
                'enabled' => $this->maintenanceOn(),
                'message' => ['en' => $this->get('maintenance.message_en'), 'hi' => $this->get('maintenance.message_hi')],
                'ends_at' => $this->get('maintenance.ends_at'),
            ],
            'versions' => [
                ...$versions,
                'message' => ['en' => $this->get('versions.message_en'), 'hi' => $this->get('versions.message_hi')],
            ],
            'registration' => ['advocates' => (bool) $this->get('registration.advocates'), 'clients' => (bool) $this->get('registration.clients')],
            'support' => [
                'email' => $this->get('support.email'),
                'phone' => $this->get('support.phone'),
                'whatsapp' => $this->get('support.whatsapp'),
                'hours' => ['en' => $this->get('support.hours_en'), 'hi' => $this->get('support.hours_hi')],
            ],
        ];
    }

    /**
     * Console view: each group's values, which keys differ from the default, last change. Phase 19 adds `min` / `max` for `int`
     * fields and `critical` (a change of the field can need re-authentication).
     *
     * @param  list<string>  $only  groups to include (default: the Phase 18 groups)
     */
    public function adminPayload(array $only = self::GROUPS): array
    {
        $rows = AppSetting::query()->with('updatedBy')->whereIn('key', array_merge(...array_map(fn (string $g) => $this->keys($g), $only)))
            ->get()->keyBy('key');
        $groups = [];
        foreach ($only as $group) {
            $fields = [];
            foreach ($this->keys($group) as $key) {
                $row = $rows->get($key);
                [$type, $extra] = self::registry()[$key];
                $field = [
                    'value' => $this->get($key),
                    'default' => $this->default($key),
                    'customized' => $row !== null,
                    'type' => $type,
                    'updated_at' => $row?->updated_at?->toIso8601String(),
                    'updated_by' => $row?->updatedBy === null ? null : ['uuid' => $row->updatedBy->uuid, 'name' => $row->updatedBy->name],
                    'critical' => $this->criticalTrigger($key)[0],
                ];
                if ($type === 'int') {
                    $field['min'] = $extra[0];
                    $field['max'] = $extra[1];
                }
                $fields[Str::after($key, '.')] = $field;
            }
            $groups[$group] = $fields;
        }

        return $groups;
    }

    /**
     * Validates and stores the given fields of one group. A field set back to its default is stored as given (explicit).
     *
     * @param  array<string, mixed>  $input  field => value (only the fields to change)
     * @return array{before: array<string, mixed>, after: array<string, mixed>}
     */
    public function update(string $group, array $input, User $actor): array
    {
        $allowed = array_map(fn (string $k) => Str::after($k, '.'), $this->keys($group));
        $unknown = array_diff(array_keys($input), $allowed);
        if ($unknown !== [] || $input === []) {
            throw ValidationException::withMessages(['settings' => [__('platform.settings_unknown')]]);
        }

        $rules = [];
        foreach ($input as $field => $_) {
            $rules[$field] = $this->rules("{$group}.{$field}");
        }
        $data = Validator::make($input, $rules)->validate();
        $data = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $data);
        foreach ($data as $field => $value) {
            $type = self::registry()["{$group}.{$field}"][0];
            if ($type === 'bool') {
                $data[$field] = (bool) $value;
            } elseif ($type === 'int') {
                $data[$field] = (int) $value;
            } elseif ($type === 'datetime' && $value !== null) {
                $data[$field] = CarbonImmutable::parse((string) $value)->utc()->toIso8601String();
            }
        }
        if ($group === 'versions') {
            $this->checkVersionOrder($data);
        }

        $before = [];
        $after = [];
        DB::transaction(function () use ($group, $data, $actor, &$before, &$after) {
            foreach ($data as $field => $value) {
                $key = "{$group}.{$field}";
                $old = $this->get($key);
                if ($old === $value && AppSetting::query()->where('key', $key)->exists()) {
                    continue;
                }
                $before[$field] = $old;
                $after[$field] = $value;
                AppSetting::query()->updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $actor->id]);
            }
        });
        $this->flush();

        return ['before' => $before, 'after' => $after];
    }

    /** Whether storing $input in $group is a critical change (re-authentication, D11). */
    public function isCritical(string $group, array $input): bool
    {
        foreach ($input as $field => $value) {
            $key = "{$group}.{$field}";
            [$critical, $trigger] = $this->criticalTrigger($key);
            if (! $critical) {
                continue;
            }
            $normalized = match (self::registry()[$key][0]) {
                'bool' => filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),
                'int' => is_numeric($value) ? (int) $value : $value,
                default => $value,
            };
            if ($normalized !== $this->get($key) && ($trigger === null || $normalized === $trigger)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a change of $key can be critical, and the value that makes it so (null = any change).
     *
     * @return array{0: bool, 1: mixed}
     */
    private function criticalTrigger(string $key): array
    {
        if (array_key_exists($key, self::CRITICAL)) {
            return [true, self::CRITICAL[$key]];
        }
        if (str_starts_with($key, 'rate_limits.') && (RateLimits::LIMITS[Str::after($key, '.')][2] ?? false)) {
            return [true, null];
        }

        return [false, null];
    }

    public function flush(): void
    {
        self::$memo = null;
        try {
            Cache::forever(self::VERSION_KEY, (string) Str::uuid());
        } catch (Throwable) {
            // The next read falls back to the database.
        }
    }

    /** @return list<string> */
    private function rules(string $key): array
    {
        [$type, $max] = self::registry()[$key];

        return match ($type) {
            'bool' => ['required', 'boolean'],
            'int' => ['required', 'integer', 'min:'.$max[0], 'max:'.$max[1]],
            'text' => ['nullable', 'string', 'max:'.$max],
            'url' => ['nullable', 'string', 'max:'.$max, 'url:https'],
            'version' => ['nullable', 'string', 'regex:/^\d{1,4}(\.\d{1,4}){0,3}$/'],
            'datetime' => ['nullable', 'date'],
            'email' => ['nullable', 'string', 'max:'.$max, 'email'],
            'phone' => ['nullable', 'string', 'regex:/^\+?[0-9][0-9 ]{5,18}$/'],
        };
    }

    /** @param  array<string, mixed>  $data */
    private function checkVersionOrder(array $data): void
    {
        foreach (self::PLATFORMS as $platform) {
            $min = array_key_exists("{$platform}_minimum", $data) ? $data["{$platform}_minimum"] : $this->get("versions.{$platform}_minimum");
            $latest = array_key_exists("{$platform}_latest", $data) ? $data["{$platform}_latest"] : $this->get("versions.{$platform}_latest");
            if (is_string($min) && is_string($latest) && version_compare($min, $latest, '>')) {
                throw ValidationException::withMessages(["{$platform}_minimum" => [__('platform.minimum_above_latest')]]);
            }
        }
    }

    /** @return array<string, mixed> */
    private function stored(): array
    {
        try {
            $version = (string) Cache::get(self::VERSION_KEY, '0');
            if (self::$memo !== null && self::$memo['version'] === $version) {
                return self::$memo['data'];
            }
            $data = Cache::remember(self::DATA_KEY.$version, self::TTL_SECONDS,
                fn () => AppSetting::query()->pluck('value', 'key')->filter(fn ($v, $k) => isset(self::registry()[$k]))->all());
            self::$memo = ['version' => $version, 'data' => $data];

            return $data;
        } catch (Throwable $e) {
            // Fallback (D3): defaults, never an error; logged without values.
            Log::warning('App settings unavailable; using defaults.', ['exception' => $e::class]);

            return [];
        }
    }
}
