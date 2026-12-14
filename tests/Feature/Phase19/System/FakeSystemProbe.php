<?php

namespace Tests\Feature\Phase19\System;

use App\Services\System\Probes\SystemProbe;

/** Phase 19 test double: no socket is opened and no real disk is measured. */
class FakeSystemProbe implements SystemProbe
{
    /** @var array{free: int, total: int}|null */
    public ?array $disk = ['free' => 50 * 1024 ** 3, 'total' => 100 * 1024 ** 3];

    public bool $port = true;

    public bool $redis = true;

    public ?int $logs = 4096;

    public ?string $executable = null;

    /** @var list<string> */
    public array $calls = [];

    public function diskSpace(string $path): ?array
    {
        $this->calls[] = 'disk';

        return $this->disk;
    }

    public function portOpen(string $host, int $port, float $timeout): bool
    {
        $this->calls[] = "port:{$port}";

        return $this->port;
    }

    public function redisPing(): bool
    {
        $this->calls[] = 'redis';

        return $this->redis;
    }

    public function directorySize(string $path): ?int
    {
        $this->calls[] = 'size';

        return $this->logs;
    }

    public function findExecutable(string $name, ?string $configured = null): ?string
    {
        $this->calls[] = "exec:{$name}";

        return $this->executable;
    }
}
