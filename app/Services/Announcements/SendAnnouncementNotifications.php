<?php

namespace App\Services\Announcements;

use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;
use App\Models\Announcement;
use App\Models\User;
use App\Services\Notifications\NotificationMessage;
use App\Services\Notifications\Notifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * In-app notifications for a published announcement (Phase 16, group C), one chunk of the audience per job: each job sends to
 * the next `legalworkspace.content.announcements.notify_chunk` users (by id) and queues the next chunk. The event key is per
 * announcement, so the Notifier's unique delivery row makes a retried or repeated job harmless. A job that runs before the
 * start (the start was moved) or after the end / archive sends nothing.
 */
class SendAnnouncementNotifications implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $announcementId, public readonly int $afterUserId = 0) {}

    public function handle(Announcements $announcements, AnnouncementAudience $audience, Notifier $notifier): void
    {
        $announcement = Announcement::query()->find($this->announcementId);
        if ($announcement === null || ! $announcement->notify || ! $announcements->isLive($announcement)) {
            return;
        }
        $chunk = max(1, (int) config('legalworkspace.content.announcements.notify_chunk', 200));
        $users = $audience->query($announcement)
            ->where('users.id', '>', $this->afterUserId)
            ->orderBy('users.id')
            ->limit($chunk)
            ->get();

        foreach ($users as $user) {
            /** @var User $user */
            $notifier->send($user, new NotificationMessage(
                NotificationCategory::AccountUpdates,
                $announcement->priority->value === 'critical' ? 'announcements.published_critical' : 'announcements.published',
                [],
                "announcement:{$announcement->id}:published",
                ['type' => 'announcement', 'announcement' => (string) $announcement->uuid],
                onlyChannels: [NotificationChannel::InApp],
            ));
        }

        if ($users->count() === $chunk) {
            self::dispatch($announcement->id, (int) $users->last()->id);
        }
    }
}
