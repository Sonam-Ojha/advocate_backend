<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A court room (bench) of a court in the shared directory (Phase 12). */
#[Fillable(['name', 'judge_name'])]
#[Hidden(['id', 'court_id', 'lookup_key', 'created_by'])]
class Courtroom extends Model
{
    use HasUuids;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return BelongsTo<Court, $this> */
    public function court(): BelongsTo
    {
        return $this->belongsTo(Court::class);
    }

    /** @return HasMany<CourtroomUpdate, $this> */
    public function updates(): HasMany
    {
        return $this->hasMany(CourtroomUpdate::class);
    }

    /** "Court No. 5", "court no 5" and "COURT NO.5" are the same room. */
    public static function lookupKey(string $name): string
    {
        return mb_substr(trim((string) preg_replace('/[^\pL\pN]+/u', ' ', mb_strtolower($name))), 0, 120);
    }
}
