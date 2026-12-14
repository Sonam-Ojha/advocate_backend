<?php

namespace App\Services\System\Probes;

use FilesystemIterator;
use Illuminate\Support\Facades\Redis;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/** The real machine (Phase 19). Every method answers null / false instead of throwing. */
class LiveSystemProbe implements SystemProbe
{
    public function diskSpace(string $path): ?array
    {
        try {
            $free = @disk_free_space($path);
            $total = @disk_total_space($path);

            return $free === false || $total === false || $total <= 0 ? null : ['free' => (int) $free, 'total' => (int) $total];
        } catch (Throwable) {
            return null;
        }
    }

    public function portOpen(string $host, int $port, float $timeout): bool
    {
        try {
            $socket = @fsockopen($host, $port, $errorCode, $errorMessage, $timeout);
            if ($socket === false) {
                return false;
            }
            fclose($socket);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function redisPing(): bool
    {
        try {
            Redis::connection()->ping();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function directorySize(string $path): ?int
    {
        try {
            if (is_file($path)) {
                return (int) filesize($path);
            }
            if (! is_dir($path)) {
                return 0;
            }
            $size = 0;
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->isFile()) {
                    $size += $file->getSize();
                }
            }

            return $size;
        } catch (Throwable) {
            return null;
        }
    }

    public function findExecutable(string $name, ?string $configured = null): ?string
    {
        if ($configured !== null && $configured !== '') {
            return is_file($configured) ? $configured : null;
        }
        try {
            return (new ExecutableFinder)->find($name);
        } catch (Throwable) {
            return null;
        }
    }
}
