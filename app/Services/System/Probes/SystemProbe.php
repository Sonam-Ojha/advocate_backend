<?php

namespace App\Services\System\Probes;

/**
 * Everything the system checks need from the machine itself (Phase 19, D7, D8, D10): disk space, a TCP port, Redis, file and
 * folder sizes, an executable. Behind an interface so tests bind a fake and never open sockets or measure real disks.
 */
interface SystemProbe
{
    /** @return array{free: int, total: int}|null bytes of the volume holding $path; null when it cannot be measured */
    public function diskSpace(string $path): ?array;

    /** Whether a TCP connection to $host:$port opens within $timeout seconds. */
    public function portOpen(string $host, int $port, float $timeout): bool;

    /** Whether the default Redis connection answers a PING. */
    public function redisPing(): bool;

    /** Total size in bytes of the files under $path (recursive); null when it cannot be read. */
    public function directorySize(string $path): ?int;

    /** Absolute path of an executable: $configured when it is a file, otherwise $name looked up on PATH; null when absent. */
    public function findExecutable(string $name, ?string $configured = null): ?string;
}
