<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A parsed bulk import that waits for its commit (Phase 16: legal library JSON, court CSV). Nothing is written to the
 * module's tables until the admin who made the preview commits it, before it expires.
 */
class AdminImportPreview extends Model
{
    use HasUuids;

    public const KIND_LEGAL_LIBRARY = 'legal_library';

    public const KIND_COURTS = 'courts';

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected $guarded = ['id'];

    protected $hidden = ['id', 'admin_user_id', 'rows'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'rows' => 'array',
            'summary' => 'array',
            'result' => 'array',
            'expires_at' => 'datetime',
            'committed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_user_id');
    }

    public function expired(): bool
    {
        return $this->expires_at->isPast();
    }
}
