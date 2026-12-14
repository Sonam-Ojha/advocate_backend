<?php

namespace App\Enums;

/** Result of one system health check (Phase 19, D7). `not_configured` = the part is not set up here; it never raises an alert. */
enum HealthStatus: string
{
    case Ok = 'ok';
    case NotConfigured = 'not_configured';
    case Warning = 'warning';
    case Critical = 'critical';

    public function rank(): int
    {
        return match ($this) {
            self::Ok, self::NotConfigured => 0,
            self::Warning => 1,
            self::Critical => 2,
        };
    }

    public function isProblem(): bool
    {
        return $this->rank() > 0;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
