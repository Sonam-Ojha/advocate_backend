<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One integration category's console settings (Phase 18, D10). Written only through App\Services\Platform\Integrations\Integrations.
 * `credentials` is encrypted with APP_KEY and hidden from every serialisation.
 */
class IntegrationSetting extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['id', 'credentials', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'credentials' => 'encrypted:array',
            'settings' => 'array',
            'last_checked_at' => 'datetime',
        ];
    }
}
