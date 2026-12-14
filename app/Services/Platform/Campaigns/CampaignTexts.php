<?php

namespace App\Services\Platform\Campaigns;

use App\Models\NotificationCampaign;

/** Looks up campaign texts for the in-app list (Phase 18): one query per campaign per request, whatever the page size. */
final class CampaignTexts
{
    /** @var array<string, NotificationCampaign|null> */
    private static array $memo = [];

    public static function find(mixed $uuid): ?NotificationCampaign
    {
        if (! is_string($uuid) || $uuid === '') {
            return null;
        }
        if (count(self::$memo) > 200) {
            self::$memo = [];
        }
        if (! array_key_exists($uuid, self::$memo)) {
            self::$memo[$uuid] = NotificationCampaign::query()->where('uuid', $uuid)->first(['id', 'uuid', 'title_en', 'title_hi', 'body_en', 'body_hi']);
        }

        return self::$memo[$uuid];
    }

    public static function forget(string $uuid): void
    {
        unset(self::$memo[$uuid]);
    }
}
