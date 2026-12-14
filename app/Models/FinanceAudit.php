<?php

namespace App\Models;

use App\Enums\FinanceAuditType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only audit entry of a money operation (Phase 13): {type, properties}.
 */
#[Fillable([])]
#[Hidden(['id', 'organization_id', 'actor_id'])]
class FinanceAudit extends Model
{
    use HasUuids;

    protected $table = 'finance_audit_logs';

    public const UPDATED_AT = null;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => FinanceAuditType::class,
            'properties' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
