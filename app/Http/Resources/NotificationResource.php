<?php

namespace App\Http\Resources;

use App\Services\Notifications\NotificationLink;
use App\Services\Notifications\NotificationMessage;
use App\Services\Platform\Campaigns\Campaigns;
use App\Services\Platform\Campaigns\CampaignTexts;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Lang;

/**
 * An in-app notification, rendered in the request's language. The stored
 * `{kind, params}` payload is never returned as-is.
 *
 * @mixin DatabaseNotification
 */
class NotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var DatabaseNotification $notification */
        $notification = $this->resource;
        $data = is_array($notification->data) ? $notification->data : [];
        $kind = is_string($data['kind'] ?? null) ? $data['kind'] : '';
        $params = array_map('strval', array_filter((array) ($data['params'] ?? []), 'is_scalar'));
        $key = $kind !== '' && Lang::has("notifications.{$kind}.title") ? "notifications.{$kind}" : 'notifications.fallback';
        // Phase 18: campaign text lives on the campaign (en + hi), never in the notification.
        $campaign = $kind === Campaigns::KIND ? CampaignTexts::find($params['campaign'] ?? null) : null;

        return [
            'id' => $notification->id,
            'kind' => $kind,
            'title' => $campaign?->localizedTitle() ?? NotificationMessage::line("{$key}.title", $params),
            'body' => $campaign?->localizedBody() ?? NotificationMessage::line("{$key}.body", $params),
            // Where a tap leads (`type` + uuids) or null; filtered again on the way out.
            'link' => NotificationLink::from((array) ($data['link'] ?? [])) ?: null,
            'read' => $notification->read_at !== null,
            'created_at' => $notification->created_at?->toIso8601String(),
        ];
    }
}
