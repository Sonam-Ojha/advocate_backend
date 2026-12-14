<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Invoice numbering and invoice details of a practice (Phase 13).
 */
#[Fillable(['invoice_prefix', 'receipt_prefix', 'number_padding', 'number_with_year', 'default_due_days', 'reminder_days', 'overdue_reminder_every', 'reminders_enabled', 'business_name', 'business_address', 'tax_id', 'tax_label', 'invoice_terms'])]
#[Hidden(['id', 'organization_id', 'updated_by'])]
class FinanceSetting extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'invoice_next_number' => 'integer',
            'receipt_next_number' => 'integer',
            'number_padding' => 'integer',
            'number_with_year' => 'boolean',
            'default_due_days' => 'integer',
            'reminder_days' => 'array',
            'overdue_reminder_every' => 'integer',
            'reminders_enabled' => 'boolean',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
