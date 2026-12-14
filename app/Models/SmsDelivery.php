<?php

namespace App\Models;

use App\Enums\SmsDeliveryStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * One SMS handed to the configured provider (provider usage and actual cost
 * for Super Admin analytics). Written by App\Services\Sms\SmsDeliveries.
 * Holds a hash of the phone number, never the number or the message text.
 */
#[Fillable(['purpose', 'user_id', 'otp_tracking_id', 'phone_hash', 'country_code', 'provider', 'provider_message_id', 'status', 'error_code', 'segments', 'cost_amount', 'cost_currency', 'sent_at', 'delivered_at', 'failed_at'])]
#[Hidden(['id', 'user_id', 'phone_hash'])]
class SmsDelivery extends Model
{
    use HasUuids;
    use MassPrunable;

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return Builder<SmsDelivery>
     */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(max(1, (int) config('legalworkspace.auth.tracking.sms_retention_days'))));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SmsDeliveryStatus::class,
            'segments' => 'integer',
            'cost_amount' => 'decimal:6',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }
}
