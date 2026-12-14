<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A legal category of the community (Phase 14), configured by the Super Admin.
 */
class CommunityCategory extends Model
{
    use HasUuids;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function label(?string $locale = null): string
    {
        return ($locale ?? app()->getLocale()) === 'hi' ? $this->name_hi : $this->name_en;
    }
}
