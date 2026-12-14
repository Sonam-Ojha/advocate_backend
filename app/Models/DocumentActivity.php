<?php

namespace App\Models;

use App\Enums\DocumentActivityType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only document activity log (written by DocumentActivityLogger). */
#[Fillable(['case_id', 'actor_id', 'actor_role', 'type', 'properties', 'ip_address', 'occurred_at'])]
#[Hidden(['id', 'document_id', 'case_id', 'actor_id', 'ip_address'])]
class DocumentActivity extends Model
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
            'type' => DocumentActivityType::class,
            'properties' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
