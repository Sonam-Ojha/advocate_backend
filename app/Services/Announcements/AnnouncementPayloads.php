<?php

namespace App\Services\Announcements;

use App\Models\Announcement;
use App\Models\AnnouncementReceipt;
use App\Models\SubscriptionPlan;

/**
 * API shapes of announcements (Phase 16, group C). Users get the text in their language (Hindi when the reader's language is
 * Hindi and a Hindi text exists, otherwise English; `content_locale` says which). Admins get both languages and the audience.
 * Title and body are plain text: clients render them as text nodes.
 */
class AnnouncementPayloads
{
    public function __construct(private readonly Announcements $announcements) {}

    /** @return array<string, mixed> */
    public function forUser(Announcement $a, ?AnnouncementReceipt $receipt, ?string $locale = null): array
    {
        $locale ??= app()->getLocale();
        $hindi = $locale === 'hi' && filled($a->title_hi) && filled($a->body_hi);

        return [
            'uuid' => $a->uuid,
            'type' => $a->type->value,
            'type_label' => __("announcements.types.{$a->type->value}", [], $locale),
            'priority' => $a->priority->value,
            'title' => $hindi ? $a->title_hi : $a->title_en,
            'body' => $hindi ? $a->body_hi : $a->body_en,
            'content_locale' => $hindi ? 'hi' : 'en',
            'starts_at' => $a->starts_at?->toIso8601String(),
            'ends_at' => $a->ends_at?->toIso8601String(),
            'published_at' => $a->published_at?->toIso8601String(),
            'requires_acknowledgement' => $a->requires_acknowledgement,
            'dismissible' => $a->dismissible,
            // Phase 18: where the clients show it, and an optional https link.
            'placement' => $a->placement ?? 'card',
            'link' => $a->link_url === null ? null : [
                'url' => $a->link_url,
                'label' => $locale === 'hi' && filled($a->link_label_hi) ? $a->link_label_hi : ($a->link_label_en ?? $a->link_url),
            ],
            'seen_at' => $receipt?->seen_at?->toIso8601String(),
            'acknowledged_at' => $receipt?->acknowledged_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, SubscriptionPlan>  $plans  plan uuid → plan (for names)
     * @return array<string, mixed>
     */
    public function forAdmin(Announcement $a, array $plans = []): array
    {
        return [
            'uuid' => $a->uuid,
            'type' => $a->type->value,
            'priority' => $a->priority->value,
            'status' => $a->status->value,
            'state' => $this->announcements->state($a),
            'title_en' => $a->title_en,
            'title_hi' => $a->title_hi,
            'body_en' => $a->body_en,
            'body_hi' => $a->body_hi,
            'audience' => [
                'roles' => array_values((array) $a->audience_roles),
                'plans' => array_map(fn (string $uuid) => [
                    'uuid' => $uuid,
                    'name' => isset($plans[$uuid]) ? $plans[$uuid]->name : null,
                    'code' => isset($plans[$uuid]) ? $plans[$uuid]->code : null,
                ], array_values((array) ($a->audience_plans ?? []))),
                'verified_only' => $a->verified_only,
            ],
            'starts_at' => $a->starts_at?->toIso8601String(),
            'ends_at' => $a->ends_at?->toIso8601String(),
            'requires_acknowledgement' => $a->requires_acknowledgement,
            'dismissible' => $a->dismissible,
            'placement' => $a->placement ?? 'card',
            'link_url' => $a->link_url,
            'link_label_en' => $a->link_label_en,
            'link_label_hi' => $a->link_label_hi,
            'notify' => $a->notify,
            'notification_queued_at' => $a->notification_queued_at?->toIso8601String(),
            'published_at' => $a->published_at?->toIso8601String(),
            'published_by' => $a->publisher === null ? null : ['uuid' => $a->publisher->uuid, 'name' => $a->publisher->name],
            'archived_at' => $a->archived_at?->toIso8601String(),
            'created_by' => $a->creator === null ? null : ['uuid' => $a->creator->uuid, 'name' => $a->creator->name],
            'created_at' => $a->created_at?->toIso8601String(),
            'updated_at' => $a->updated_at?->toIso8601String(),
        ];
    }
}
