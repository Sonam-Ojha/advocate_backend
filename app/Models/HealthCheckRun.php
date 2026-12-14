<?php

namespace App\Models;

use App\Enums\HealthStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One run of the system health checks (Phase 19, D7). Written only by App\Services\System\SystemHealth; pruned after 30 days. */
class HealthCheckRun extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $hidden = ['id', 'triggered_by'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => HealthStatus::class, 'checks' => 'array', 'changes' => 'array'];
    }
}
