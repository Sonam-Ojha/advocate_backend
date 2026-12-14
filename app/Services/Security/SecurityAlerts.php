<?php

namespace App\Services\Security;

use App\Enums\AdminStatus;
use App\Enums\AuthChannel;
use App\Enums\AuthEventType;
use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;
use App\Enums\SecurityAlertRule;
use App\Enums\SecurityAlertSeverity;
use App\Enums\SecurityAlertStatus;
use App\Models\AuthEvent;
use App\Models\PlatformAdmin;
use App\Models\SecurityAlert;
use App\Models\User;
use App\Services\Admin\AdminAccess;
use App\Services\Notifications\NotificationMessage;
use App\Services\Notifications\Notifier;
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;

/**
 * Suspicious sign-in alerts (Phase 19, D4). Called by `AuthEvents` after a sign-in event is recorded and by the two-factor
 * service; the only writer of `security_alerts` rows. Every entry point is wrapped: an alert never breaks a sign-in.
 *
 * Rules: `new_device`, `failed_attempts_account`, `failed_attempts_network`, `admin_new_device`, `admin_two_factor_failures`
 * (thresholds from SecuritySettings). One row per rule, subject and hour (`dedupe_key`), later matches raise `occurrences`.
 * People are told through the Notifier (category `account_updates`): `security_new_sign_in` (website and console sign-ins;
 * app sign-ins keep their existing new-device notice), `security_failed_attempts` (at most once an hour); admins with
 * `security.view` get `security_alert_admin` for every new high alert. Only the masked network and the device label are kept.
 */
class SecurityAlerts
{
    /** Most recent events read for one check (keeps each check cheap). */
    private const SCAN_LIMIT = 2000;

    public function __construct(
        private readonly SecuritySettings $settings,
        private readonly Notifier $notifier,
        private readonly AdminAccess $access,
    ) {}

    /** After a recorded successful sign-in. */
    public function afterSignIn(AuthEvent $event, User $user, bool $admin, bool $registration = false): void
    {
        $this->safely(function () use ($event, $user, $admin, $registration) {
            if ($registration) {
                return;
            }
            $label = DeviceLabel::fromUserAgent($event->user_agent);
            $network = NetworkMask::mask($event->ip_address);
            $earlier = AuthEvent::query()->where('type', AuthEventType::LoginSucceeded)->where('user_id', $user->id)
                ->whereKeyNot($event->id)->exists();
            if (! $earlier) {
                return; // the first sign-in on record is not "new"
            }
            $since = now()->subDays($this->settings->newDeviceDays());
            $seen = AuthEvent::query()->where('type', AuthEventType::LoginSucceeded)->where('user_id', $user->id)
                ->whereKeyNot($event->id)->where('occurred_at', '>=', $since)
                ->latest('id')->limit(500)->get(['user_agent', 'ip_address'])
                ->contains(fn (AuthEvent $e) => DeviceLabel::fromUserAgent($e->user_agent) === $label && NetworkMask::mask($e->ip_address) === $network);
            if ($seen) {
                return;
            }
            $rule = $admin ? SecurityAlertRule::AdminNewDevice : SecurityAlertRule::NewDevice;
            $channel = $event->channel instanceof AuthChannel ? $event->channel->value : null;
            [$alert, $created] = $this->raise($rule, $user, $network, $label, $channel,
                'u'.$user->id.':'.substr(hash('sha256', $label.'|'.$network), 0, 12), ['days' => $this->settings->newDeviceDays()]);
            if (! $created) {
                return;
            }
            // App sign-ins already get the new-device notice (AuthSession); never a second one.
            if ($admin || $channel !== AuthChannel::App->value) {
                $this->tell($user, 'security_new_sign_in', ['device' => $label], "security-new-sign-in:{$alert->uuid}");
            }
        });
    }

    /** After a recorded failed sign-in. */
    public function afterFailure(AuthEvent $event): void
    {
        $this->safely(function () use ($event) {
            $window = $this->settings->failedWindowMinutes();
            $since = now()->subMinutes($window);
            $user = $event->user_id === null ? null : User::query()->find($event->user_id);
            $network = NetworkMask::mask($event->ip_address);
            $label = DeviceLabel::fromUserAgent($event->user_agent);
            $channel = $event->channel instanceof AuthChannel ? $event->channel->value : null;

            if ($user !== null) {
                $failures = AuthEvent::query()->where('type', AuthEventType::LoginFailed)->where('user_id', $user->id)
                    ->where('occurred_at', '>=', $since)->count();
                if ($failures >= $this->settings->failedAccountThreshold()) {
                    [, $created] = $this->raise(SecurityAlertRule::FailedAttemptsAccount, $user, $network, $label, $channel,
                        'u'.$user->id, ['failures' => $failures, 'window_minutes' => $window]);
                    if ($created) {
                        $this->tellFailures($user);
                    }
                }
            }

            if ($network !== null) {
                [$failures, $accounts] = $this->networkFailures($event->ip_address, $network, $since);
                if ($failures >= $this->settings->failedNetworkThreshold() && $accounts >= 2) {
                    $this->raise(SecurityAlertRule::FailedAttemptsNetwork, null, $network, null, $channel,
                        'n'.$network, ['failures' => $failures, 'accounts' => $accounts, 'window_minutes' => $window]);
                }
            }
        });
    }

    /** Wrong two-factor codes in a row for a console admin ($failures = the run so far). */
    public function twoFactorFailures(User $user, int $failures, ?string $ip, ?string $userAgent): void
    {
        $this->safely(function () use ($user, $failures, $ip, $userAgent) {
            if ($failures < $this->settings->twoFactorFailureThreshold()) {
                return;
            }
            [, $created] = $this->raise(SecurityAlertRule::AdminTwoFactorFailures, $user, NetworkMask::mask($ip),
                DeviceLabel::fromUserAgent($userAgent), AuthChannel::Web->value, 'u'.$user->id, ['failures' => $failures]);
            if ($created) {
                $this->tellFailures($user);
            }
        });
    }

    /**
     * Creates the alert of this rule, subject and hour, or counts one more occurrence of it.
     *
     * @param  array<string, int>  $details  counts only
     * @return array{0: SecurityAlert, 1: bool} the alert and whether it is new
     */
    private function raise(SecurityAlertRule $rule, ?User $user, ?string $network, ?string $label, ?string $channel, string $subject, array $details): array
    {
        $key = mb_substr($rule->value.':'.$subject.':'.now()->format('YmdH'), 0, 160);
        $existing = SecurityAlert::query()->where('dedupe_key', $key)->first();
        if ($existing === null) {
            try {
                $alert = SecurityAlert::query()->create([
                    'rule' => $rule,
                    'severity' => $rule->severity(),
                    'status' => SecurityAlertStatus::Open,
                    'user_id' => $user?->id,
                    'network' => $network,
                    'device_label' => $label,
                    'channel' => $channel,
                    'dedupe_key' => $key,
                    'occurrences' => 1,
                    'details' => $details,
                    'first_seen_at' => now(),
                    'last_seen_at' => now(),
                ]);
                if ($rule->severity() === SecurityAlertSeverity::High) {
                    $this->tellAdmins($alert);
                }

                return [$alert, true];
            } catch (UniqueConstraintViolationException) {
                $existing = SecurityAlert::query()->where('dedupe_key', $key)->firstOrFail();
            }
        }
        SecurityAlert::query()->whereKey($existing->id)->increment('occurrences', 1, ['last_seen_at' => now(), 'details' => json_encode($details)]);

        return [$existing->refresh(), false];
    }

    /** @return array{0: int, 1: int} failures from the network in the window, and distinct accounts or identifiers among them */
    private function networkFailures(?string $ip, string $network, mixed $since): array
    {
        $query = AuthEvent::query()->where('type', AuthEventType::LoginFailed)->where('occurred_at', '>=', $since)->whereNotNull('ip_address');
        if (str_ends_with($network, '/24') && str_contains((string) $ip, '.') && ! str_contains((string) $ip, ':')) {
            $query->where('ip_address', 'like', substr($network, 0, (int) strrpos($network, '.') + 1).'%');
        } elseif (str_contains((string) $ip, ':')) {
            $query->where('ip_address', 'like', '%:%');
        }
        $rows = $query->latest('id')->limit(self::SCAN_LIMIT)->get(['ip_address', 'user_id', 'identifier_hash'])
            ->filter(fn (AuthEvent $e) => NetworkMask::mask($e->ip_address) === $network);
        $accounts = $rows->map(fn (AuthEvent $e) => $e->user_id !== null ? 'u'.$e->user_id : ($e->identifier_hash !== null ? 'h'.$e->identifier_hash : null))
            ->filter()->unique()->count();

        return [$rows->count(), $accounts];
    }

    private function tellFailures(User $user): void
    {
        $this->tell($user, 'security_failed_attempts', [], 'security-failed:'.$user->id.':'.now()->format('YmdH'));
    }

    /** @param  array<string, string>  $params */
    private function tell(User $user, string $kind, array $params, string $eventKey): void
    {
        $this->notifier->send($user, new NotificationMessage(NotificationCategory::AccountUpdates, $kind, $params, $eventKey, ['type' => 'account_security']));
    }

    /** Every active admin who may see security alerts gets an in-app notice of a new high alert. */
    private function tellAdmins(SecurityAlert $alert): void
    {
        PlatformAdmin::query()->with('user')->where('status', AdminStatus::Active)->get()
            ->each(function (PlatformAdmin $admin) use ($alert) {
                $user = $admin->user;
                if ($user === null || ! $user->isActive() || ! $this->access->can($user, 'security.view')) {
                    return;
                }
                $this->notifier->send($user, new NotificationMessage(NotificationCategory::AccountUpdates, 'security_alert_admin',
                    [], "security-alert:{$alert->uuid}", ['type' => 'security_alert', 'alert' => (string) $alert->uuid],
                    onlyChannels: [NotificationChannel::InApp]));
            });
    }

    private function safely(callable $check): void
    {
        try {
            $check();
        } catch (Throwable $e) {
            report(new \RuntimeException('Security alert check failed: '.class_basename($e).': '.$e->getMessage()));
        }
    }
}
