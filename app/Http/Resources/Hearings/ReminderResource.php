<?php

namespace App\Http\Resources\Hearings;

use App\Models\HearingReminder;
use App\Models\NotificationDelivery;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A planned or sent reminder of one hearing, with what each channel did
 * (advocates only). No addresses or message text.
 *
 * @mixin HearingReminder
 */
class ReminderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var HearingReminder $reminder */
        $reminder = $this->resource;

        return [
            'uuid' => $reminder->uuid,
            'audience' => $reminder->audience->value,
            'recipient' => $reminder->user?->name,
            'days_before' => $reminder->days_before,
            'hearing_date' => $reminder->hearing_date->toDateString(),
            'remind_at' => $reminder->remind_at->toIso8601String(),
            'status' => $reminder->status->value,
            'skip_reason' => $reminder->skip_reason,
            'sent_at' => $reminder->sent_at?->toIso8601String(),
            'deliveries' => $reminder->relationLoaded('deliveries') ? $reminder->deliveries->map(fn (NotificationDelivery $d) => [
                'channel' => $d->channel->value,
                'provider' => $d->provider,
                'status' => $d->status->value,
                'error_code' => $d->error_code,
                'sent_at' => $d->sent_at?->toIso8601String(),
            ])->values()->all() : [],
        ];
    }
}
