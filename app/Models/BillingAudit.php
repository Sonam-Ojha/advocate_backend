<?php

namespace App\Models;

use App\Enums\BillingAuditType;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Billing audit log (Phase 11): who changed which plan, setting,
 * subscription or complimentary access, and every payment outcome.
 * Written only through App\Services\Billing\BillingAuditLog; entries hold
 * `{type, properties}` and are never edited or deleted.
 */
#[Hidden(['id', 'user_id', 'actor_id'])]
class BillingAudit extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'billing_audit_logs';

    protected $guarded = ['id', 'uuid'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => BillingAuditType::class,
            'properties' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id')->withTrashed();
    }
}
