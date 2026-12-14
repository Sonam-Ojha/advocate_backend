<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One occurrence of an error group (Phase 19, D9): when, where and on which surface; no user, IP or request data. */
class ErrorOccurrence extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $hidden = ['id', 'error_group_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }

    /** @return BelongsTo<ErrorGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(ErrorGroup::class, 'error_group_id');
    }
}
