<?php

namespace App\Services\Platform\Integrations;

use App\Enums\NotificationChannel;
use App\Models\IntegrationSetting;
use App\Models\User;
use App\Services\Admin\AdminAudit;
use App\Services\Billing\Gateways\PaymentGateways;
use App\Services\Notifications\ChannelDrivers;
use App\Support\Api\ApiAbort;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Integration settings from the console (Phase 18, docs/PHASE_18_PLAN.md D10; docs/INTEGRATIONS.md). The registry below maps each
 * category's switch, provider and fields to the configuration keys the existing drivers already read, so a saved value simply
 * takes the place of the `.env` value (`apply()`, at boot and after every change); nothing saved = `.env` as before.
 *
 * Rules: credentials are write-only (encrypted with APP_KEY, never returned, logged or audited: the console sees "set" and the last
 * four characters of long values); a provider without a driver can hold credentials but cannot be selected (`implemented` false);
 * `check()` validates the configuration only and never calls a provider; the mock payment gateway and the log adapters still refuse
 * production on their own. Queue workers are told to restart after a change so they read the new values.
 */
class Integrations
{
    public const VERSION_KEY = 'platform.integrations.version';

    private const DATA_KEY = 'platform.integrations.rows.';

    /**
     * category => [enabled config key|null, provider config key, providers => [key => [implemented, credentials, settings, required]]]
     * Field maps: field => config key (null = stored for a future driver, applied nowhere yet).
     */
    public const REGISTRY = [
        'payment' => [
            'enabled' => null,
            'provider' => 'legalworkspace.subscriptions.gateway',
            'providers' => [
                'none' => ['implemented' => true, 'credentials' => [], 'settings' => [], 'required' => []],
                'mock' => ['implemented' => true, 'credentials' => ['webhook_secret' => 'legalworkspace.subscriptions.gateways.mock.webhook_secret'], 'settings' => [], 'required' => []],
                'razorpay' => ['implemented' => true, 'credentials' => [
                    'key_id' => 'legalworkspace.subscriptions.gateways.razorpay.key_id',
                    'key_secret' => 'legalworkspace.subscriptions.gateways.razorpay.key_secret',
                    'webhook_secret' => 'legalworkspace.subscriptions.gateways.razorpay.webhook_secret',
                ], 'settings' => [], 'required' => ['key_id', 'key_secret', 'webhook_secret']],
                'cashfree' => ['implemented' => true, 'credentials' => [
                    'client_id' => 'legalworkspace.subscriptions.gateways.cashfree.client_id',
                    'client_secret' => 'legalworkspace.subscriptions.gateways.cashfree.client_secret',
                ], 'settings' => [], 'required' => ['client_id', 'client_secret']],
            ],
        ],
        'push' => [
            'enabled' => 'legalworkspace.notifications.channels.push.enabled',
            'provider' => 'legalworkspace.notifications.channels.push.provider',
            'providers' => [
                'log' => ['implemented' => true, 'credentials' => [], 'settings' => [], 'required' => []],
                'expo' => ['implemented' => true, 'credentials' => ['access_token' => 'legalworkspace.notifications.channels.push.expo_access_token'], 'settings' => [], 'required' => []],
                'fcm' => ['implemented' => false, 'credentials' => ['service_account_json' => null], 'settings' => ['project_id' => null], 'required' => ['service_account_json']],
            ],
        ],
        'email' => [
            'enabled' => 'legalworkspace.notifications.channels.mail.enabled',
            'provider' => 'mail.default',
            'common' => ['from_address' => 'mail.from.address', 'from_name' => 'mail.from.name'],
            'providers' => [
                'log' => ['implemented' => true, 'credentials' => [], 'settings' => [], 'required' => []],
                'smtp' => ['implemented' => true, 'credentials' => ['username' => 'mail.mailers.smtp.username', 'password' => 'mail.mailers.smtp.password'],
                    'settings' => ['host' => 'mail.mailers.smtp.host', 'port' => 'mail.mailers.smtp.port'], 'required' => ['host']],
            ],
        ],
        'sms' => [
            'enabled' => 'legalworkspace.notifications.channels.sms.enabled',
            'provider' => 'legalworkspace.notifications.channels.sms.provider',
            'providers' => [
                'log' => ['implemented' => true, 'credentials' => [], 'settings' => [], 'required' => []],
                'msg91' => ['implemented' => false, 'credentials' => ['auth_key' => null], 'settings' => ['sender_id' => null, 'dlt_template_id' => null], 'required' => ['auth_key', 'sender_id']],
                'twilio' => ['implemented' => false, 'credentials' => ['account_sid' => null, 'auth_token' => null], 'settings' => ['from_number' => null], 'required' => ['account_sid', 'auth_token', 'from_number']],
            ],
        ],
        'whatsapp' => [
            'enabled' => 'legalworkspace.notifications.channels.whatsapp.enabled',
            'provider' => 'legalworkspace.notifications.channels.whatsapp.provider',
            'providers' => [
                'log' => ['implemented' => true, 'credentials' => [], 'settings' => [], 'required' => []],
                'meta_cloud' => ['implemented' => false, 'credentials' => ['access_token' => null], 'settings' => ['phone_number_id' => null], 'required' => ['access_token', 'phone_number_id']],
                'gupshup' => ['implemented' => false, 'credentials' => ['api_key' => null], 'settings' => ['app_name' => null, 'source_number' => null], 'required' => ['api_key', 'source_number']],
            ],
        ],
    ];

    /** @var array<string, array<string, mixed>>|null raw rows of this process (credentials still encrypted) */
    private static ?array $memo = null;

    private static ?string $memoVersion = null;

    /** @var array<string, mixed> the .env values before the first overlay (a singleton per application) */
    private array $envValues = [];

    public function __construct(private readonly AdminAudit $audit) {}

    /** @return list<string> */
    public function categories(): array
    {
        return array_keys(self::REGISTRY);
    }

    /** Puts saved values in place of the .env values. Safe before the migration has run and when the store is down. */
    public function apply(): void
    {
        $rows = $this->rows();
        foreach (self::REGISTRY as $category => $definition) {
            $row = $rows[$category] ?? null;
            $credentials = $row === null ? [] : $this->decrypt($row['credentials'] ?? null);
            $settings = (array) ($row['settings'] ?? []);
            $this->put($definition['enabled'], $row['enabled'] ?? null);
            $this->put($definition['provider'], $row['provider'] ?? null);
            foreach ($definition['common'] ?? [] as $field => $key) {
                $this->put($key, $settings['_common'][$field] ?? null);
            }
            foreach ($definition['providers'] as $provider => $fields) {
                foreach ($fields['credentials'] as $field => $key) {
                    $this->put($key, $credentials[$provider][$field] ?? null);
                }
                foreach ($fields['settings'] as $field => $key) {
                    $this->put($key, $settings[$provider][$field] ?? null);
                }
            }
        }
    }

    /**
     * @param  array{enabled?: bool|null, provider?: string|null}  $changes  null = back to .env
     */
    public function updateCategory(string $category, array $changes, string $reason, User $actor): void
    {
        $definition = $this->definition($category);
        if (array_key_exists('provider', $changes) && $changes['provider'] !== null) {
            $provider = $definition['providers'][$changes['provider']] ?? null;
            if ($provider === null) {
                throw ValidationException::withMessages(['provider' => __('integrations.errors.unknown_provider')]);
            }
            if (! $provider['implemented']) {
                ApiAbort::with(__('integrations.errors.driver_missing'), 'driver_missing', 422);
            }
        }
        if (array_key_exists('enabled', $changes) && $definition['enabled'] === null) {
            throw ValidationException::withMessages(['enabled' => __('integrations.errors.no_switch')]);
        }

        $this->write($category, function (IntegrationSetting $row) use ($changes) {
            foreach (['enabled', 'provider'] as $field) {
                if (array_key_exists($field, $changes)) {
                    $row->{$field} = $changes[$field];
                }
            }
        }, $reason, $actor, 'integrations.category.updated');
    }

    /**
     * @param  array<string, string|null>  $credentials  field => new value (null = remove the saved value; absent = unchanged)
     * @param  array<string, string|int|null>  $settings
     */
    public function updateProvider(string $category, string $provider, array $credentials, array $settings, string $reason, User $actor): void
    {
        $definition = $this->definition($category);
        $fields = $definition['providers'][$provider] ?? null;
        if ($fields === null) {
            throw ValidationException::withMessages(['provider' => __('integrations.errors.unknown_provider')]);
        }
        $allowedSettings = $fields['settings'] + ($definition['common'] ?? []);
        foreach (array_keys($credentials) as $field) {
            if (! array_key_exists($field, $fields['credentials'])) {
                throw ValidationException::withMessages(["credentials.{$field}" => __('integrations.errors.unknown_field')]);
            }
        }
        foreach (array_keys($settings) as $field) {
            if (! array_key_exists($field, $allowedSettings)) {
                throw ValidationException::withMessages(["settings.{$field}" => __('integrations.errors.unknown_field')]);
            }
        }

        $this->write($category, function (IntegrationSetting $row) use ($provider, $credentials, $settings, $definition) {
            $saved = (array) ($row->credentials ?? []);
            foreach ($credentials as $field => $value) {
                if ($value === null || trim((string) $value) === '') {
                    unset($saved[$provider][$field]);
                } else {
                    $saved[$provider][$field] = trim((string) $value);
                }
            }
            $row->credentials = array_filter($saved) ?: null;
            $savedSettings = (array) ($row->settings ?? []);
            foreach ($settings as $field => $value) {
                $bucket = array_key_exists($field, $definition['common'] ?? []) ? '_common' : $provider;
                if ($value === null || $value === '') {
                    unset($savedSettings[$bucket][$field]);
                } else {
                    $savedSettings[$bucket][$field] = is_int($value) ? $value : trim((string) $value);
                }
            }
            $row->settings = array_filter($savedSettings) ?: null;
        }, $reason, $actor, 'integrations.provider.updated', $provider);
    }

    /**
     * Configuration check only (no provider is called): switch, provider, driver and required fields.
     *
     * @return array{result: string, missing: list<string>}
     */
    public function check(string $category, User $actor): array
    {
        $definition = $this->definition($category);
        $provider = (string) config($definition['provider'], '');
        $fields = $definition['providers'][$provider] ?? null;
        $missing = [];
        $result = 'ok';
        if ($definition['enabled'] !== null && ! config($definition['enabled'])) {
            $result = 'disabled';
        } elseif ($fields === null || $provider === 'none') {
            $result = 'provider_not_selected';
        } elseif (! $fields['implemented']) {
            $result = 'driver_missing';
        } else {
            foreach ($fields['required'] as $field) {
                $key = $fields['credentials'][$field] ?? $fields['settings'][$field] ?? null;
                if ($key === null || (string) config($key, '') === '') {
                    $missing[] = $field;
                }
            }
            if ($missing !== []) {
                $result = 'credentials_missing';
            } elseif ($category === 'payment' && ! (app(PaymentGateways::class)->driver($provider)?->available() ?? false)) {
                $result = 'not_available_here';
            } elseif (in_array($provider, ['log'], true)) {
                $result = app()->isProduction() ? 'log_driver_in_production' : 'development_only';
            }
        }

        $row = IntegrationSetting::query()->firstOrNew(['category' => $category]);
        $row->forceFill(['last_checked_at' => now(), 'last_check_result' => $result, 'updated_by' => $row->updated_by ?? $actor->id])->save();
        $this->audit->record('integrations.checked', 'integrations', ['type' => 'integration', 'uuid' => null], null,
            ['category' => $category, 'provider' => $provider, 'result' => $result], actor: $actor);
        $this->flush();

        return ['result' => $result, 'missing' => $missing];
    }

    /** @return list<array<string, mixed>> the console view; never a credential value */
    public function adminPayload(): array
    {
        $rows = IntegrationSetting::query()->get()->keyBy('category');
        $out = [];
        foreach (self::REGISTRY as $category => $definition) {
            /** @var IntegrationSetting|null $row */
            $row = $rows[$category] ?? null;
            $credentials = (array) ($row?->credentials ?? []);
            $settings = (array) ($row?->settings ?? []);
            $selected = (string) config($definition['provider'], '');
            $providers = [];
            foreach ($definition['providers'] as $key => $fields) {
                $providers[] = [
                    'key' => $key,
                    'implemented' => $fields['implemented'],
                    'selected' => $key === $selected,
                    'credentials' => array_map(fn (string $field) => $this->credentialState($credentials[$key][$field] ?? null,
                        $fields['credentials'][$field], $field), array_keys($fields['credentials'])),
                    'settings' => array_map(fn (string $field) => [
                        'key' => $field,
                        'value' => $settings[$key][$field] ?? ($fields['settings'][$field] === null ? null : config($fields['settings'][$field])),
                        'source' => isset($settings[$key][$field]) ? 'console' : ($fields['settings'][$field] !== null && $this->envHas($fields['settings'][$field]) ? 'env' : 'none'),
                    ], array_keys($fields['settings'])),
                    'required' => $fields['required'],
                ];
            }
            $out[] = [
                'category' => $category,
                'has_switch' => $definition['enabled'] !== null,
                'enabled' => $definition['enabled'] === null ? null : (bool) config($definition['enabled']),
                'enabled_source' => $row?->enabled === null ? 'env' : 'console',
                'provider' => $selected,
                'provider_source' => $row?->provider === null ? 'env' : 'console',
                'common' => array_map(fn (string $field) => [
                    'key' => $field,
                    'value' => config($definition['common'][$field]),
                    'source' => isset($settings['_common'][$field]) ? 'console' : 'env',
                ], array_keys($definition['common'] ?? [])),
                'providers' => $providers,
                'channel_active' => $this->channelActive($category),
                // The log adapters and the payment sandbox deliver nothing real: the console must not call them "delivering".
                'development_only' => in_array($selected, ['log', 'mock'], true),
                'last_checked_at' => $row?->last_checked_at?->toIso8601String(),
                'last_check_result' => $row?->last_check_result,
                'updated_at' => $row?->updated_at?->toIso8601String(),
            ];
        }

        return $out;
    }

    public function flush(): void
    {
        Cache::forever(self::VERSION_KEY, (string) Str::uuid());
        self::$memo = null;
        self::$memoVersion = null;
        $this->restoreEnv();
        $this->apply();
        // Queue workers read the configuration once; ask them to restart (same as `php artisan queue:restart`).
        try {
            Cache::forever('illuminate:queue:restart', now()->getTimestamp());
        } catch (Throwable) {
            // No cache: workers pick the change up on their next restart.
        }
    }

    /** @param  callable(IntegrationSetting): void  $change */
    private function write(string $category, callable $change, string $reason, User $actor, string $action, ?string $provider = null): void
    {
        DB::transaction(function () use ($category, $change, $reason, $actor, $action, $provider) {
            $row = IntegrationSetting::query()->lockForUpdate()->firstOrNew(['category' => $category]);
            $before = $this->auditState($row);
            $change($row);
            $row->updated_by = $actor->id;
            $row->save();
            $this->audit->record($action, 'integrations', ['type' => 'integration', 'uuid' => null],
                ['category' => $category, 'provider_fields' => $provider, ...$before], ['category' => $category, 'provider_fields' => $provider, ...$this->auditState($row)],
                $reason, actor: $actor);
        });
        $this->flush();
    }

    /** Which fields are set, never their values. @return array<string, mixed> */
    private function auditState(IntegrationSetting $row): array
    {
        $set = [];
        foreach ((array) ($row->credentials ?? []) as $provider => $fields) {
            foreach ((array) $fields as $field => $value) {
                $set[] = "{$provider}.{$field}";
            }
        }
        sort($set);

        return ['enabled' => $row->enabled, 'provider' => $row->provider, 'credentials_set' => $set, 'settings' => $row->settings];
    }

    /** @return array<string, mixed> */
    private function credentialState(?string $saved, ?string $key, string $field): array
    {
        $value = $saved ?? ($key === null ? null : config($key));
        $value = is_string($value) && $value !== '' ? $value : null;

        return [
            'key' => $field,
            'set' => $value !== null,
            'hint' => $value !== null && mb_strlen($value) >= 12 ? '••••'.mb_substr($value, -4) : null,
            'source' => $saved !== null ? 'console' : ($value !== null ? 'env' : 'none'),
        ];
    }

    private function channelActive(string $category): ?bool
    {
        return match ($category) {
            'payment' => app(PaymentGateways::class)->active() !== null,
            'push', 'sms', 'whatsapp' => app(ChannelDrivers::class)->enabled(NotificationChannel::from($category)),
            'email' => app(ChannelDrivers::class)->enabled(NotificationChannel::Email),
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private function definition(string $category): array
    {
        $definition = self::REGISTRY[$category] ?? null;
        if ($definition === null) {
            throw ValidationException::withMessages(['category' => __('integrations.errors.unknown_category')]);
        }

        return $definition;
    }

    private function put(?string $key, mixed $value): void
    {
        if ($key === null) {
            return;
        }
        if (! array_key_exists($key, $this->envValues)) {
            $this->envValues[$key] = config($key);
        }
        config([$key => $value ?? $this->envValues[$key]]);
    }

    private function restoreEnv(): void
    {
        foreach ($this->envValues as $key => $value) {
            config([$key => $value]);
        }
    }

    private function envHas(string $key): bool
    {
        $value = array_key_exists($key, $this->envValues) ? $this->envValues[$key] : config($key);

        return $value !== null && $value !== '';
    }

    /** @return array<string, mixed> */
    private function decrypt(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        try {
            return (array) json_decode(Crypt::decryptString($raw), true);
        } catch (Throwable) {
            Log::warning('Integration credentials could not be decrypted (APP_KEY changed?); the .env values apply.');

            return [];
        }
    }

    /** @return array<string, array<string, mixed>> raw rows (credentials still encrypted), cached with a version key */
    private function rows(): array
    {
        try {
            $version = Cache::get(self::VERSION_KEY);
            if (! is_string($version)) {
                Cache::add(self::VERSION_KEY, $new = (string) Str::uuid());
                $version = (string) Cache::get(self::VERSION_KEY, $new);
            }
            if (self::$memo !== null && self::$memoVersion === $version) {
                return self::$memo;
            }
            $rows = Cache::remember(self::DATA_KEY.$version, 3600, fn () => IntegrationSetting::query()->get()
                ->mapWithKeys(fn (IntegrationSetting $row) => [$row->category => [
                    'enabled' => $row->enabled,
                    'provider' => $row->provider,
                    'credentials' => $row->getRawOriginal('credentials'),
                    'settings' => $row->settings,
                ]])->all());
            self::$memo = $rows;
            self::$memoVersion = $version;

            return $rows;
        } catch (Throwable $e) {
            // Before the migration, or the database / cache is down: the .env values apply.
            if (! str_contains($e->getMessage(), 'integration_settings')) {
                Log::warning('Integration settings unavailable; .env values apply.', ['error' => class_basename($e)]);
            }

            return [];
        }
    }
}
