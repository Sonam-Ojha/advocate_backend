<?php

namespace App\Services\Courts;

final class CourtTestResult
{
    public function __construct(public readonly bool $ok, public readonly ?string $errorCode = null) {}
}
