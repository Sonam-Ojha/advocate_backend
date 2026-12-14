<?php

namespace App\Http\Resources;

use App\Models\NotificationDelivery;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Lang;

/**
 * One entry of a user's delivery history, titled in the request's language.
 *
 * @mixin NotificationDelivery
 */
class DeliveryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var NotificationDelivery $delivery */
        $delivery = $this->resource;
        $params = array_map('strval', array_filter((array) ($delivery->params ?? []), 'is_scalar'));
        $key = Lang::has("notifications.{$delivery->kind}.title") ? "notifications.{$delivery->kind}" : 'notifications.fallback';

        return [
            'uuid' => $delivery->uuid,
            'category' => $delivery->category->value,
            'kind' => $delivery->kind,
            'title' => __("{$key}.title", $params),
            'channel' => $delivery->channel->value,
            'provider' => $delivery->provider,
            'status' => $delivery->status->value,
            'error_code' => $delivery->error_code,
            'created_at' => $delivery->created_at?->toIso8601String(),
            'sent_at' => $delivery->sent_at?->toIso8601String(),
            'delivered_at' => $delivery->delivered_at?->toIso8601String(),
            'failed_at' => $delivery->failed_at?->toIso8601String(),
        ];
    }
}
