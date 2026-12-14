<?php

namespace App\Services\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Date grouping that works on SQLite (development, tests) and MySQL / MariaDB (production), plus PostgreSQL (Phase 17, D15).
 * A UTC timestamp column becomes a calendar day in the platform timezone by adding the timezone's UTC offset (no timezone
 * tables are needed in MySQL). The offset is taken at the middle of the requested range: exact for zones without daylight
 * saving time (India), and at most one hour off around a daylight saving change elsewhere (documented).
 */
final class SqlDates
{
    /** SQL expression: the calendar day (YYYY-MM-DD) of a UTC timestamp column in $tz. */
    public static function localDate(string $column, string $tz, CarbonImmutable $at, ?ConnectionInterface $db = null): string
    {
        $minutes = intdiv(CarbonImmutable::parse($at)->setTimezone($tz)->getOffset(), 60);
        $driver = ($db ?? DB::connection())->getDriverName();

        return match ($driver) {
            'sqlite' => sprintf("date(%s, '%s%d minutes')", $column, $minutes < 0 ? '-' : '+', abs($minutes)),
            'mysql', 'mariadb' => sprintf('DATE(DATE_ADD(%s, INTERVAL %d MINUTE))', $column, $minutes),
            'pgsql' => sprintf("CAST((%s + INTERVAL '%d minutes') AS DATE)", $column, $minutes),
            default => throw new RuntimeException("Unsupported database driver for analytics: {$driver}"),
        };
    }

    /** SQL expression: the month (YYYY-MM) of a day expression or a DATE column. */
    public static function month(string $dateExpression, ?ConnectionInterface $db = null): string
    {
        $driver = ($db ?? DB::connection())->getDriverName();

        return match ($driver) {
            'pgsql' => "to_char({$dateExpression}, 'YYYY-MM')",
            default => "substr({$dateExpression}, 1, 7)", // SQLite and MySQL (a DATE converts to 'YYYY-MM-DD')
        };
    }

    /** SQL expression: the first 10 characters (YYYY-MM-DD) of a DATE column (SQLite may hold 'Y-m-d 00:00:00'). */
    public static function day(string $column, ?ConnectionInterface $db = null): string
    {
        $driver = ($db ?? DB::connection())->getDriverName();

        return $driver === 'pgsql' ? "to_char({$column}, 'YYYY-MM-DD')" : "substr({$column}, 1, 10)";
    }
}
