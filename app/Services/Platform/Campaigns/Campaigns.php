<?php

namespace App\Services\Platform\Campaigns;

use App\Enums\AdvocateVerificationStatus;
use App\Enums\CampaignStatus;
use App\Enums\DeliveryStatus;
use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;
use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Jobs\SendNotificationCampaign;
use App\Models\NotificationCampaign;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\User;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\AdminSearch;
use App\Services\Notifications\ChannelDrivers;
use App\Services\Notifications\NotificationMessage;
use App\Services\Notifications\Notifier;
use App\Support\Api\ApiAbort;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Notification campaigns and templates (Phase 18, docs/PHASE_18_PLAN.md D9; docs/NOTIFICATION_CAMPAIGNS.md). The only writer of
 * `notification_campaigns` / `notification_templates`. Sending goes through the Notifier, one person at a time, with the event key
 * `campaign:{uuid}`: a retried job or a second worker never sends twice. Category `account_updates`, so people who switched a
 * channel off for platform messages are respected, except for emergency campaigns (in-app and push only, re-auth required).
 * The audience is resolved when sending starts: active advocate and client accounts only, never Super Admin-only accounts.
 */
class Campaigns
{
    public const KIND = 'platform_campaign';

    public const AUDIENCES = ['all', 'advocates', 'clients', 'selected'];

    /** Channels a campaign may use (SMS and WhatsApp have no real provider yet). */
    public const CHANNELS = ['in_app', 'push', 'email'];

    public const MAX_SELECTED = 500;

    private const CHUNK = 200;

    public function __construct(
        private readonly AdminAudit $audit,
        private readonly Notifier $notifier,
        private readonly ChannelDrivers $drivers,
    ) {}

    // Templates ---------------------------------------------------------------------------------------------------------------

    /** @param  array<string, mixed>  $data */
    public function saveTemplate(?NotificationTemplate $template, array $data, User $actor): NotificationTemplate
    {
        $before = $template?->only(['name', 'title_en', 'title_hi', 'body_en', 'body_hi']);
        $template ??= new NotificationTemplate(['created_by' => $actor->id]);
        $template->fill(array_intersect_key($data, array_flip(['name', 'title_en', 'title_hi', 'body_en', 'body_hi'])));
        $template->updated_by = $actor->id;
        $template->save();
        $this->audit->record($before === null ? 'notifications.template.created' : 'notifications.template.updated', 'notifications',
            ['type' => 'notification_template', 'uuid' => $template->uuid], $before, $template->only(['name', 'title_en', 'title_hi']), actor: $actor);

        return $template;
    }

    public function archiveTemplate(NotificationTemplate $template, User $actor): NotificationTemplate
    {
        $template->forceFill(['archived_at' => $template->archived_at ?? now(), 'updated_by' => $actor->id])->save();
        $this->audit->record('notifications.template.archived', 'notifications', ['type' => 'notification_template', 'uuid' => $template->uuid],
            null, ['name' => $template->name], actor: $actor);

        return $template;
    }

    // Campaigns ---------------------------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $data  title_en, title_hi, body_en, body_hi, audience, filters, channels, emergency, users (uuids)
     */
    public function save(?NotificationCampaign $campaign, array $data, User $actor, ?NotificationTemplate $template = null): NotificationCampaign
    {
        if ($campaign !== null && ! $campaign->status->editable()) {
            ApiAbort::with(__('campaigns.errors.not_editable'), 'campaign_not_editable', 422);
        }
        if ($template !== null) {
            foreach (['title_en', 'title_hi', 'body_en', 'body_hi'] as $field) {
                $data[$field] ??= $template->{$field};
            }
        }

        return DB::transaction(function () use ($campaign, $data, $actor, $template) {
            $before = $campaign === null ? null : $this->snapshot($campaign);
            $campaign ??= new NotificationCampaign(['status' => CampaignStatus::Draft, 'created_by' => $actor->id, 'audience' => 'all']);
            $fill = array_intersect_key($data, array_flip(['title_en', 'title_hi', 'body_en', 'body_hi', 'audience', 'filters', 'emergency']));
            $campaign->fill($fill);
            if ($template !== null) {
                $campaign->template_id = $template->id;
            }
            if (array_key_exists('channels', $data) || ! $campaign->exists) {
                $campaign->channels = $this->channels((array) ($data['channels'] ?? ['in_app']), (bool) $campaign->emergency);
            } else {
                $campaign->channels = $this->channels((array) $campaign->channels, (bool) $campaign->emergency);
            }
            if ($campaign->audience !== 'advocates') {
                $campaign->filters = null;
            }
            $campaign->save();

            if (array_key_exists('users', $data) || $campaign->audience !== 'selected') {
                $ids = $campaign->audience === 'selected'
                    ? User::query()->whereIn('uuid', array_slice(array_values((array) ($data['users'] ?? [])), 0, self::MAX_SELECTED))->pluck('id')->all()
                    : [];
                $campaign->recipients()->sync($ids);
            }

            $this->audit->record($before === null ? 'notifications.campaign.created' : 'notifications.campaign.updated', 'notifications',
                ['type' => 'notification_campaign', 'uuid' => $campaign->uuid], $before, $this->snapshot($campaign), actor: $actor);

            return $campaign;
        });
    }

    /** Sends now (queued) or at $at. Refuses an empty audience. */
    public function send(NotificationCampaign $campaign, User $actor, string $reason, ?Carbon $at = null): NotificationCampaign
    {
        if (! $campaign->status->editable()) {
            ApiAbort::with(__('campaigns.errors.not_editable'), 'campaign_not_editable', 422);
        }
        if ($this->audienceQuery($campaign)->count() === 0) {
            ApiAbort::with(__('campaigns.errors.no_recipients'), 'no_recipients', 422);
        }
        $before = $this->snapshot($campaign);
        if ($at !== null && $at->isFuture()) {
            $campaign->forceFill(['status' => CampaignStatus::Scheduled, 'scheduled_at' => $at, 'sent_by' => $actor->id])->save();
            $action = 'notifications.campaign.scheduled';
        } else {
            $campaign->forceFill(['status' => CampaignStatus::Sending, 'scheduled_at' => null, 'started_at' => now(), 'sent_by' => $actor->id])->save();
            $action = 'notifications.campaign.sent';
        }
        $this->audit->record($action, 'notifications', ['type' => 'notification_campaign', 'uuid' => $campaign->uuid],
            $before, $this->snapshot($campaign), $reason, actor: $actor);
        if ($campaign->status === CampaignStatus::Sending) {
            SendNotificationCampaign::dispatch($campaign->id)->afterCommit();
        }

        return $campaign->refresh();
    }

    public function cancel(NotificationCampaign $campaign, string $reason, User $actor): NotificationCampaign
    {
        if (! $campaign->status->editable()) {
            ApiAbort::with(__('campaigns.errors.not_editable'), 'campaign_not_editable', 422);
        }
        $before = $this->snapshot($campaign);
        $campaign->forceFill(['status' => CampaignStatus::Cancelled, 'cancel_reason' => $reason])->save();
        $this->audit->record('notifications.campaign.cancelled', 'notifications', ['type' => 'notification_campaign', 'uuid' => $campaign->uuid],
            $before, $this->snapshot($campaign), $reason, actor: $actor);

        return $campaign;
    }

    /** Called every minute: starts due scheduled campaigns and resumes sends a worker left unfinished. @return int campaigns queued */
    public function dispatchDue(): int
    {
        $queued = 0;
        $due = NotificationCampaign::query()->where('status', CampaignStatus::Scheduled->value)->where('scheduled_at', '<=', now())->get();
        foreach ($due as $campaign) {
            $updated = NotificationCampaign::query()->whereKey($campaign->id)->where('status', CampaignStatus::Scheduled->value)
                ->update(['status' => CampaignStatus::Sending->value, 'started_at' => now(), 'updated_at' => now()]);
            if ($updated === 1) {
                SendNotificationCampaign::dispatch($campaign->id);
                $queued++;
            }
        }
        $stuck = NotificationCampaign::query()->where('status', CampaignStatus::Sending->value)
            ->where('updated_at', '<', now()->subMinutes(30))->get();
        foreach ($stuck as $campaign) {
            $campaign->touch();
            SendNotificationCampaign::dispatch($campaign->id);
            $queued++;
        }

        return $queued;
    }

    /** The job body: one Notifier call per person (duplicates are skipped by the delivery key), then the saved counts. */
    public function deliver(NotificationCampaign $campaign): void
    {
        if ($campaign->status !== CampaignStatus::Sending) {
            return;
        }
        $message = $this->message($campaign);
        $count = 0;
        $this->audienceQuery($campaign)->with('roles')->chunkById(self::CHUNK, function ($users) use ($message, &$count, $campaign) {
            foreach ($users as $user) {
                $this->notifier->send($user, $message);
                $count++;
            }
            $campaign->touch();
        });

        $campaign->forceFill([
            'status' => CampaignStatus::Sent,
            'finished_at' => now(),
            'recipients_count' => $count,
            'stats' => $this->liveStats($campaign),
        ])->save();
    }

    /** @return Builder<User> */
    public function audienceQuery(NotificationCampaign $campaign): Builder
    {
        return $this->audience($campaign->audience, (array) $campaign->filters,
            $campaign->audience === 'selected' ? $campaign->recipients()->pluck('users.id')->all() : []);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<int>  $selected
     * @return Builder<User>
     */
    public function audience(string $audience, array $filters = [], array $selected = []): Builder
    {
        $roles = match ($audience) {
            'advocates' => [PlatformRole::Advocate->value],
            'clients' => [PlatformRole::Client->value],
            default => [PlatformRole::Advocate->value, PlatformRole::Client->value],
        };
        $query = User::query()->where('status', UserStatus::Active->value)->role($roles);
        if ($audience === 'selected') {
            $query->whereIn('users.id', $selected === [] ? [0] : $selected);
        }
        if ($audience === 'advocates' && ! empty($filters['verified_only'])) {
            $query->whereHas('advocateProfile', fn ($q) => $q->where('verification_status', AdvocateVerificationStatus::Verified->value));
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<int>  $selected
     * @return array{advocates: int, clients: int, total: int}
     */
    public function counts(string $audience, array $filters = [], array $selected = []): array
    {
        $total = $this->audience($audience, $filters, $selected)->count();
        $advocates = $audience === 'clients' ? 0 : $this->audience($audience, $filters, $selected)->role(PlatformRole::Advocate->value)->count();

        return ['advocates' => $advocates, 'clients' => max(0, $total - $advocates), 'total' => $total];
    }

    /**
     * Delivery counts by channel and status, and the most common failure codes. Live while delivery rows exist, the saved counts
     * after they are pruned.
     *
     * @return array<string, mixed>
     */
    public function report(NotificationCampaign $campaign): array
    {
        $live = $this->liveStats($campaign);

        return $live['total'] > 0 || $campaign->stats === null ? $live : $campaign->stats;
    }

    /** @return array<string, mixed> */
    public function present(NotificationCampaign $campaign, bool $detail = false): array
    {
        $out = [
            'uuid' => $campaign->uuid,
            'title_en' => $campaign->title_en,
            'title_hi' => $campaign->title_hi,
            'audience' => $campaign->audience,
            'filters' => (object) ($campaign->filters ?? []),
            'channels' => array_values((array) $campaign->channels),
            'emergency' => $campaign->emergency,
            'status' => $campaign->status->value,
            'scheduled_at' => $campaign->scheduled_at?->toIso8601String(),
            'started_at' => $campaign->started_at?->toIso8601String(),
            'finished_at' => $campaign->finished_at?->toIso8601String(),
            'recipients_count' => $campaign->recipients_count,
            'created_at' => $campaign->created_at?->toIso8601String(),
            'created_by' => $campaign->creator === null ? null : ['uuid' => $campaign->creator->uuid, 'name' => $campaign->creator->name],
            'sent_by' => $campaign->sender === null ? null : ['uuid' => $campaign->sender->uuid, 'name' => $campaign->sender->name],
        ];
        if ($detail) {
            $out += [
                'body_en' => $campaign->body_en,
                'body_hi' => $campaign->body_hi,
                'cancel_reason' => $campaign->cancel_reason,
                'template' => $campaign->template === null ? null : ['uuid' => $campaign->template->uuid, 'name' => $campaign->template->name],
                'selected' => $campaign->audience === 'selected'
                    ? $campaign->recipients()->with('roles')->limit(self::MAX_SELECTED)->get()->map(fn (User $u) => [
                        'uuid' => $u->uuid, 'name' => $u->name,
                        'roles' => $u->getRoleNames()->intersect([PlatformRole::Advocate->value, PlatformRole::Client->value])->values()->all(),
                        'email' => AdminSearch::maskEmail($u->email), 'phone' => AdminSearch::maskPhone($u->phone),
                    ])->values()->all()
                    : [],
                'audience_counts' => $campaign->status->editable()
                    ? $this->counts($campaign->audience, (array) $campaign->filters, $campaign->recipients()->pluck('users.id')->all())
                    : null,
                'report' => $campaign->status === CampaignStatus::Sending || $campaign->status === CampaignStatus::Sent ? $this->report($campaign) : null,
                'available_channels' => $this->availableChannels(),
            ];
        }

        return $out;
    }

    /** @return array<string, bool> channel => whether this deployment delivers on it */
    public function availableChannels(): array
    {
        $out = [];
        foreach (self::CHANNELS as $channel) {
            $out[$channel] = $this->drivers->enabled(NotificationChannel::from($channel));
        }

        return $out;
    }

    public function message(NotificationCampaign $campaign): NotificationMessage
    {
        $texts = ['en' => ['title' => $campaign->title_en, 'body' => $campaign->body_en]];
        $texts['hi'] = ['title' => $campaign->title_hi ?: $campaign->title_en, 'body' => $campaign->body_hi ?: $campaign->body_en];

        return new NotificationMessage(
            category: NotificationCategory::AccountUpdates,
            kind: self::KIND,
            params: ['campaign' => $campaign->uuid],
            eventKey: "campaign:{$campaign->uuid}",
            data: ['type' => 'campaign', 'campaign' => $campaign->uuid],
            onlyChannels: array_map(fn (string $c) => NotificationChannel::from($c), (array) $campaign->channels),
            campaignId: $campaign->id,
            texts: $texts,
            ignorePreferences: (bool) $campaign->emergency,
        );
    }

    /** @return list<string> */
    private function channels(array $requested, bool $emergency): array
    {
        $allowed = $emergency ? ['in_app', 'push'] : self::CHANNELS;
        $channels = array_values(array_unique(['in_app', ...array_intersect($requested, $allowed)]));
        sort($channels);

        return $channels;
    }

    /** @return array<string, mixed> */
    private function liveStats(NotificationCampaign $campaign): array
    {
        $rows = NotificationDelivery::query()->where('notification_campaign_id', $campaign->id)
            ->selectRaw('channel, status, COUNT(*) as total')->groupBy('channel', 'status')->get();
        $byChannel = [];
        $total = 0;
        foreach ($rows as $row) {
            $channel = $row->channel instanceof \BackedEnum ? $row->channel->value : (string) $row->channel;
            $status = $row->status instanceof \BackedEnum ? $row->status->value : (string) $row->status;
            $byChannel[$channel] ??= array_fill_keys(array_map(fn (DeliveryStatus $s) => $s->value, DeliveryStatus::cases()), 0);
            $byChannel[$channel][$status] = (int) $row->total;
            $total += (int) $row->total;
        }
        $failures = NotificationDelivery::query()->where('notification_campaign_id', $campaign->id)
            ->whereIn('status', [DeliveryStatus::Failed->value, DeliveryStatus::Skipped->value])->whereNotNull('error_code')
            ->selectRaw('error_code, COUNT(*) as total')->groupBy('error_code')->orderByDesc('total')->limit(10)
            ->pluck('total', 'error_code')->map(fn ($n) => (int) $n)->all();

        return ['total' => $total, 'channels' => (object) $byChannel, 'failures' => (object) $failures];
    }

    /** @return array<string, mixed> */
    private function snapshot(NotificationCampaign $campaign): array
    {
        return [
            'title_en' => $campaign->title_en, 'audience' => $campaign->audience, 'filters' => $campaign->filters,
            'channels' => $campaign->channels, 'emergency' => (bool) $campaign->emergency, 'status' => $campaign->status?->value,
            'scheduled_at' => $campaign->scheduled_at?->toIso8601String(),
        ];
    }
}
