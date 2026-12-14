<?php

namespace App\Models;

use App\Enums\CaseActivityType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Case timeline / activity history entry. Written by
 * App\Services\Practice\CaseActivityLogger; never edited afterwards.
 */
#[Fillable(['actor_id', 'type', 'client_visible', 'title', 'description', 'properties', 'occurred_at'])]
#[Hidden(['id', 'case_id', 'actor_id'])]
class CaseActivity extends Model
{
    use HasUuids;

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
            'type' => CaseActivityType::class,
            'client_visible' => 'boolean',
            'properties' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
