<?php

namespace App\Services\Announcements;

use App\Enums\AnnouncementPriority;
use App\Enums\AnnouncementStatus;
use App\Enums\AnnouncementType;
use App\Models\Announcement;
use App\Models\AnnouncementReceipt;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Announcements (Phase 16, group C): the only writer of `announcements` and `announcement_receipts`. Admins create drafts,
 * publish (a future start = scheduled), archive, and delete drafts only. Users get the announcements that are published,
 * started, not ended, meant for them (AnnouncementAudience) and not dismissed. Notifications on publish go through the queued
 * SendAnnouncementNotifications job (in-app only, idempotent event key per announcement and user).
 */
class Announcements
{
    public function __construct(private readonly AnnouncementAudience $audience) {}

    /** @param  array<string, mixed>  $data */
    public function create(array $data, User $actor): Announcement
    {
        return Announcement::query()->create([
            ...$this->attributes($data),
            'status' => AnnouncementStatus::Draft,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);
    }

    /** @param  array<string, mixed>  $data */
    public function update(Announcement $announcement, array $data, User $actor): Announcement
    {
        $wasNotifying = $announcement->notify;
        $oldStart = $announcement->starts_at?->getTimestamp();
        $announcement->fill([...$this->attributes($data, $announcement), 'updated_by' => $actor->id])->save();

        if ($announcement->status === AnnouncementStatus::Published && $announcement->notify) {
            $startChanged = $announcement->starts_at?->getTimestamp() !== $oldStart;
            if (! $wasNotifying || ($startChanged && $announcement->starts_at?->isFuture())) {
                $this->queueNotifications($announcement);
            }
        }

        return $announcement;
    }

    public function publish(Announcement $announcement, User $actor): Announcement
    {
        DB::transaction(function () use ($announcement, $actor) {
            $announcement->forceFill([
                'status' => AnnouncementStatus::Published,
                'published_at' => now(),
                'published_by' => $actor->id,
                'updated_by' => $actor->id,
            ])->save();
        });
        if ($announcement->notify) {
            $this->queueNotifications($announcement);
        }

        return $announcement;
    }

    public function archive(Announcement $announcement, User $actor): Announcement
    {
        $announcement->forceFill([
            'status' => AnnouncementStatus::Archived,
            'archived_at' => now(),
            'archived_by' => $actor->id,
            'updated_by' => $actor->id,
        ])->save();

        return $announcement;
    }

    /** Drafts only (the caller checks the status). */
    public function delete(Announcement $announcement): void
    {
        $announcement->delete();
    }

    /** draft | scheduled | active | ended | archived */
    public function state(Announcement $announcement, ?Carbon $now = null): string
    {
        $now ??= now();

        return match ($announcement->status) {
            AnnouncementStatus::Draft => 'draft',
            AnnouncementStatus::Archived => 'archived',
            AnnouncementStatus::Published => match (true) {
                $announcement->starts_at !== null && $announcement->starts_at->greaterThan($now) => 'scheduled',
                $announcement->ends_at !== null && $announcement->ends_at->lessThanOrEqualTo($now) => 'ended',
                default => 'active',
            },
        };
    }

    public function isLive(Announcement $announcement): bool
    {
        return $this->state($announcement) === 'active';
    }

    /**
     * Live announcements for the user, most important first, with their receipts (dismissed ones left out).
     *
     * @return Collection<int, array{announcement: Announcement, receipt: AnnouncementReceipt|null}>
     */
    public function activeFor(User $user): Collection
    {
        $user->loadMissing(['roles', 'subscription', 'advocateProfile']);
        $now = now();
        $candidates = Announcement::query()
            ->where('status', AnnouncementStatus::Published->value)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->orderByDesc('published_at')
            ->limit(100)
            ->get()
            ->filter(fn (Announcement $a) => $this->audience->matches($a, $user));

        $receipts = AnnouncementReceipt::query()->where('user_id', $user->id)
            ->whereIn('announcement_id', $candidates->pluck('id'))->get()->keyBy('announcement_id');

        return $candidates
            ->map(fn (Announcement $a) => ['announcement' => $a, 'receipt' => $receipts->get($a->id)])
            ->reject(fn (array $row) => $row['receipt']?->dismissed_at !== null)
            ->sort(function (array $x, array $y) {
                $rank = $y['announcement']->priority->rank() <=> $x['announcement']->priority->rank();

                return $rank !== 0 ? $rank : ($y['announcement']->published_at?->getTimestamp() ?? 0) <=> ($x['announcement']->published_at?->getTimestamp() ?? 0);
            })
            ->values();
    }

    /** A live announcement meant for the user, or 404. */
    public function findFor(User $user, string $uuid): Announcement
    {
        $announcement = Announcement::query()->where('uuid', $uuid)->first();
        $user->loadMissing(['roles', 'subscription', 'advocateProfile']);
        if ($announcement === null || ! $this->isLive($announcement) || ! $this->audience->matches($announcement, $user)) {
            throw (new ModelNotFoundException)->setModel(Announcement::class);
        }

        return $announcement;
    }

    /** @param  'seen_at'|'acknowledged_at'|'dismissed_at'  $field */
    public function mark(Announcement $announcement, User $user, string $field): AnnouncementReceipt
    {
        $receipt = AnnouncementReceipt::query()->firstOrCreate(['announcement_id' => $announcement->id, 'user_id' => $user->id]);
        $changes = [];
        foreach ($field === 'seen_at' ? ['seen_at'] : ['seen_at', $field] as $column) {
            if ($receipt->{$column} === null) {
                $changes[$column] = now();
            }
        }
        if ($changes !== []) {
            $receipt->forceFill($changes)->save();
        }

        return $receipt;
    }

    /** @return array{audience_estimate: int, seen: int, acknowledged: int, dismissed: int} */
    public function stats(Announcement $announcement): array
    {
        $row = AnnouncementReceipt::query()->where('announcement_id', $announcement->id)
            ->selectRaw('COUNT(seen_at) AS seen, COUNT(acknowledged_at) AS acknowledged, COUNT(dismissed_at) AS dismissed')
            ->first();

        return [
            'audience_estimate' => $this->audience->query($announcement)->count(),
            'seen' => (int) ($row->seen ?? 0),
            'acknowledged' => (int) ($row->acknowledged ?? 0),
            'dismissed' => (int) ($row->dismissed ?? 0),
        ];
    }

    private function queueNotifications(Announcement $announcement): void
    {
        $announcement->forceFill(['notification_queued_at' => now()])->save();
        $job = SendAnnouncementNotifications::dispatch($announcement->id);
        if ($announcement->starts_at !== null && $announcement->starts_at->isFuture()) {
            $job->delay($announcement->starts_at);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data, ?Announcement $current = null): array
    {
        $out = [];
        foreach (['title_en', 'title_hi', 'body_en', 'body_hi', 'verified_only', 'requires_acknowledgement', 'dismissible', 'notify',
            'placement', 'link_url', 'link_label_en', 'link_label_hi'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = is_string($data[$key]) ? trim($data[$key]) : $data[$key];
            }
        }
        foreach (['title_hi', 'body_hi', 'link_url', 'link_label_en', 'link_label_hi'] as $key) {
            if (array_key_exists($key, $out) && $out[$key] === '') {
                $out[$key] = null;
            }
        }
        if (array_key_exists('type', $data)) {
            $out['type'] = AnnouncementType::from($data['type']);
        }
        if (array_key_exists('priority', $data)) {
            $out['priority'] = AnnouncementPriority::from($data['priority'] ?? 'normal');
        }
        if (array_key_exists('audience_roles', $data)) {
            $out['audience_roles'] = array_values(array_unique((array) $data['audience_roles']));
        }
        if (array_key_exists('audience_plans', $data)) {
            $plans = array_values(array_unique((array) ($data['audience_plans'] ?? [])));
            $out['audience_plans'] = $plans === [] ? null : $plans;
        }
        foreach (['starts_at', 'ends_at'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = $data[$key] === null ? null : Carbon::parse($data[$key])->utc();
            }
        }
        if ($current === null) {
            $out += ['priority' => AnnouncementPriority::Normal, 'dismissible' => true, 'requires_acknowledgement' => false,
                'verified_only' => false, 'notify' => false, 'placement' => 'card'];
        }

        return $out;
    }
}
