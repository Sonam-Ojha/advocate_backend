<?php

namespace App\Services\Notifications;

use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;

/**
 * Something to tell one user, as structured data: the translation kind
 * (lang notifications.<kind>.title/body) and its parameters. Each channel
 * renders it in the recipient's language. `eventKey` identifies the event
 * (e.g. "reminder:42"); together with the recipient and channel it makes
 * the delivery unique, so retries never send twice.
 */
final class NotificationMessage
{
    /**
     * @param  array<string, string>  $params
     * @param  array<string, string>  $data  small routing hints for push (uuids only, no practice text)
     * @param  array<int, NotificationChannel>|null  $onlyChannels  limit delivery to these channels (chat: push only, Phase 14)
     * @param  array<string, array{title: string, body: string}>|null  $texts  Phase 18 campaigns: text written by the platform team,
     *                                                                         per locale (`en` required); never stored in notifications
     *                                                                         or delivery rows, which keep only the campaign uuid
     * @param  bool  $ignorePreferences  Phase 18 emergency campaigns: every channel the deployment has (still limited by $onlyChannels)
     */
    public function __construct(
        public readonly NotificationCategory $category,
        public readonly string $kind,
        public readonly array $params,
        public readonly string $eventKey,
        public readonly array $data = [],
        public readonly ?int $organizationId = null,
        public readonly ?int $reminderId = null,
        public readonly ?array $onlyChannels = null,
        public readonly ?int $campaignId = null,
        public readonly ?array $texts = null,
        public readonly bool $ignorePreferences = false,
    ) {}

    public function title(?string $locale = null): string
    {
        if ($this->texts !== null) {
            return $this->texts[$locale ?? app()->getLocale()]['title'] ?? $this->texts['en']['title'];
        }

        return self::line("notifications.{$this->kind}.title", $this->params, $locale);
    }

    public function body(?string $locale = null): string
    {
        if ($this->texts !== null) {
            return $this->texts[$locale ?? app()->getLocale()]['body'] ?? $this->texts['en']['body'];
        }

        return self::line("notifications.{$this->kind}.body", $this->params, $locale);
    }

    /**
     * A notification line: one with a `count` parameter may have plural forms ("{1} 1 hearing today|[2,*] :count
     * hearings today"); any other line is translated as it is.
     *
     * @param  array<string, mixed>  $params
     */
    public static function line(string $key, array $params, ?string $locale = null): string
    {
        if (isset($params['count']) && is_numeric($params['count'])) {
            return trans_choice($key, (int) $params['count'], $params, $locale);
        }

        return __($key, $params, $locale);
    }
}
