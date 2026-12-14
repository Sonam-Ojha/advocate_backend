<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Community guidelines (Phase 14), one row, edited by the Super Admin.
 */
class CommunitySetting extends Model
{
    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'guidelines_version' => 'integer',
        ];
    }
}
