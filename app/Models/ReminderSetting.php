<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/** A practice's hearing reminder timings (Phase 07). Read through App\Services\Reminders\ReminderSettings. */
#[Fillable(['advocate_days', 'client_days', 'send_time', 'client_reminders'])]
#[Hidden(['id', 'organization_id', 'updated_by'])]
class ReminderSetting extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'advocate_days' => 'array',
            'client_days' => 'array',
            'client_reminders' => 'boolean',
        ];
    }
}
