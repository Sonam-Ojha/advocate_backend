<?php

namespace App\Models;

use App\Enums\ChamberActivityType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Chamber audit log entry (Phase 08). Written only through
 * App\Services\Chambers\ChamberAudit; properties hold keys and values,
 * never translated text.
 */
#[Fillable(['organization_id', 'actor_id', 'subject_user_id', 'type', 'subject_type', 'subject_uuid', 'subject_label', 'properties'])]
#[Hidden(['id', 'organization_id', 'actor_id', 'subject_user_id'])]
class ChamberActivity extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ChamberActivityType::class,
            'properties' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return BelongsTo<User, $this> */
    public function subjectUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subject_user_id');
    }
}
