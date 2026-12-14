<?php

namespace App\Services\System;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Scheduler heartbeat (Phase 19, D7): `legalworkspace:heartbeat` runs every minute and writes the time to the cache; the
 * `scheduler` health check reads its age. A missing or old heartbeat means scheduled work (hearing reminders included) stopped.
 */
class SystemHeartbeat
{
    private const KEY = 'legalworkspace:system:heartbeat';

    public function beat(): void
    {
        Cache::forever(self::KEY, now()->utc()->toIso8601String());
    }

    public function last(): ?CarbonImmutable
    {
        try {
            $value = Cache::get(self::KEY);

            return is_string($value) ? CarbonImmutable::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
