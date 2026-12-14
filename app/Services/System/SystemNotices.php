<?php

namespace App\Services\System;

use App\Enums\AdminPermission;
use App\Enums\AdminStatus;
use App\Enums\NotificationCategory;
use App\Models\BackupRun;
use App\Models\ErrorGroup;
use App\Models\PlatformAdmin;
use App\Models\User;
use App\Services\Admin\AdminAccess;
use App\Services\Notifications\NotificationMessage;
use App\Services\Notifications\Notifier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * System messages to the console admins who hold `system.view` (Phase 19, D7–D9): health state changes and recoveries, new or
 * returning error groups, failed backups. Category `account_updates`, through the Notifier (in-app; email and other channels
 * follow the admin's own choices and what the deployment delivers). Params are codes and counts only: never a path, a message
 * text, a secret or practice data. Sending never throws.
 */
class SystemNotices
{
    public function __construct(private readonly Notifier $notifier, private readonly AdminAccess $access) {}

    /** @return Collection<int, User> active admins (Owner Admin included) that hold system.view */
    public function recipients(): Collection
    {
        $users = User::query()->whereIn('id', PlatformAdmin::query()->where('status', AdminStatus::Active->value)->select('user_id'))->get();

        return $users->filter(fn (User $user) => $this->access->can($user, AdminPermission::SystemView))->values();
    }

    public function healthChanged(string $check, string $status, string $code, string $runUuid): void
    {
        $this->toAll('system_health_alert', ['check' => $check, 'status' => $status, 'code' => $code],
            "system:health:{$check}:{$status}:{$runUuid}", ['type' => 'system_health', 'check' => $check]);
    }

    public function healthRecovered(string $check, string $runUuid): void
    {
        $this->toAll('system_health_recovered', ['check' => $check], "system:health:{$check}:recovered:{$runUuid}",
            ['type' => 'system_health', 'check' => $check]);
    }

    public function errorGroup(ErrorGroup $group, bool $regression): void
    {
        $this->toAll('system_error_alert', [
            'source' => $group->source->value,
            'kind' => $regression ? 'regression' : 'new',
            'count' => (string) $group->count,
        ], 'system:error:'.$group->uuid.':'.now()->utc()->format('YmdH'), ['type' => 'system_error', 'error' => (string) $group->uuid]);
    }

    public function backupFailed(BackupRun $run): void
    {
        $this->toAll('system_backup_failed', ['code' => (string) $run->error_code], 'system:backup:'.$run->uuid.':failed',
            ['type' => 'system_backup', 'backup' => (string) $run->uuid]);
    }

    /**
     * @param  array<string, string>  $params
     * @param  array<string, string>  $link
     */
    private function toAll(string $kind, array $params, string $eventKey, array $link): void
    {
        try {
            foreach ($this->recipients() as $user) {
                try {
                    $this->notifier->send($user, new NotificationMessage(NotificationCategory::AccountUpdates, $kind, $params, $eventKey, $link));
                } catch (Throwable $e) {
                    Log::warning('System notice failed.', ['kind' => $kind, 'error' => class_basename($e)]);
                }
            }
        } catch (Throwable $e) {
            Log::warning('System notice recipients unavailable.', ['kind' => $kind, 'error' => class_basename($e)]);
        }
    }
}
