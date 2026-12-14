<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One remote application setting (Phase 18). Read and written only through App\Services\Platform\AppSettings.
 *
 * @property string $key
 * @property mixed $value
 */
class AppSetting extends Model
{
    protected $fillable = ['key', 'value', 'updated_by'];

    protected $hidden = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['value' => 'json'];
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
