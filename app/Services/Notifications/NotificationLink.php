<?php

namespace App\Services\Notifications;

/**
 * Routing hints of a notification (Phase 14): where a tap in the in-app list leads. They are the
 * message's push `data` — a `type` plus uuids — filtered so that only short identifier-like values
 * pass (no spaces, so no names, titles or other free text can ever be stored or returned).
 */
final class NotificationLink
{
    private const MAX_KEYS = 6;

    /**
     * @param  array<mixed>  $data
     * @return array<string, string>
     */
    public static function from(array $data): array
    {
        $link = [];
        foreach ($data as $key => $value) {
            if (count($link) >= self::MAX_KEYS) {
                break;
            }
            if (is_string($key) && preg_match('/^[a-z_]{1,30}$/', $key) === 1
                && is_string($value) && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $value) === 1) {
                $link[$key] = $value;
            }
        }

        return isset($link['type']) ? $link : [];
    }
}
