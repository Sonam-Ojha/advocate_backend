<?php

namespace App\Models;

use App\Enums\CourtType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A court in the shared directory (Phase 12). Not practice data: every
 * advocate sees the same list. Added by advocates and the Super Admin, never seeded.
 */
#[Fillable(['name', 'type', 'city', 'state'])]
#[Hidden(['id', 'lookup_key', 'created_by'])]
class Court extends Model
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
        return ['type' => CourtType::class, 'is_active' => 'boolean'];
    }

    /** @return HasMany<Courtroom, $this> */
    public function courtrooms(): HasMany
    {
        return $this->hasMany(Courtroom::class);
    }

    /** The same court written slightly differently must give the same key. */
    public static function lookupKey(string $name, ?string $city): string
    {
        $clean = fn (?string $value): string => trim((string) preg_replace('/[^\pL\pN]+/u', ' ', mb_strtolower((string) $value)));

        return mb_substr($clean($name).'|'.$clean($city), 0, 250);
    }
}
