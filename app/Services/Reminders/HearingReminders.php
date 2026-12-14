<?php

namespace App\Services\Reminders;

use App\Enums\CaseStatus;
use App\Enums\ReminderAudience;
use App\Enums\ReminderStatus;
use App\Enums\UserStatus;
use App\Jobs\SendHearingReminder;
use App\Models\Client;
use App\Models\Hearing;
use App\Models\HearingReminder;
use App\Models\LegalCase;
use App\Services\Hearings\HearingMessages;
use App\Services\Notifications\Notifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Plans, claims and sends hearing reminders.
 *
 * plan() is idempotent: it works out which reminders a hearing should have
 * now (recipients × days before, at the practice's send time) and reconciles
 * the stored rows — new date ⇒ old pending reminders cancelled, new ones
 * planned; a reminder that already went out is never planned again
 * (unique dedupe key: hearing + recipient + hearing date + days before).
 * Every change that can affect reminders calls plan() / planCase():
 * hearing created, moved, held, adjourned or cancelled; case archived,
 * restored or closed; clients linked or unlinked; invitation accepted;
 * reminder settings changed.
 *
 * Sending: the scheduler (legalworkspace:send-hearing-reminders, every
 * minute) claims due reminders atomically (pending → queued) and queues one
 * SendHearingReminder job each; the job re-checks that the reminder is still
 * valid and hands it to Notifier.
 */
class HearingReminders
{
    public function __construct(
        private readonly ReminderSettings $settings,
        private readonly Notifier $notifier,
        private readonly HearingMessages $messages,
    ) {}

    public function plan(Hearing $hearing): void
    {
        $hearing->loadMissing(['legalCase.organization']);
        $desired = $this->desired($hearing);

        DB::transaction(function () use ($hearing, $desired) {
            $existing = HearingReminder::query()->where('hearing_id', $hearing->id)->lockForUpdate()->get()->keyBy('dedupe_key');

            foreach ($existing as $key => $reminder) {
                if ($reminder->status === ReminderStatus::Pending && ! isset($desired[$key])) {
                    $reminder->forceFill(['status' => ReminderStatus::Cancelled, 'cancelled_at' => now()])->save();
                }
            }

            foreach ($desired as $key => $plan) {
                $reminder = $existing->get($key);
                if ($reminder === null) {
                    HearingReminder::query()->create([...$plan, 'dedupe_key' => $key, 'status' => ReminderStatus::Pending]);
                } elseif (in_array($reminder->status, [ReminderStatus::Pending, ReminderStatus::Cancelled], true)) {
                    // Same hearing date again (or a new send time): revive / move it; never one that went out.
                    $reminder->forceFill(['remind_at' => $plan['remind_at'], 'status' => ReminderStatus::Pending, 'cancelled_at' => null])->save();
                }
            }
        });
    }

    public function planCase(LegalCase $case): void
    {
        $case->hearings()
            ->where(fn ($q) => $q->where('status', 'scheduled')->orWhereHas('reminders', fn ($r) => $r->where('status', ReminderStatus::Pending->value)))
            ->get()
            ->each(fn (Hearing $hearing) => $this->plan($hearing->setRelation('legalCase', $case)));
    }

    /** A client was linked to an account, archived or restored: re-plan their cases. */
    public function planClient(Client $client): void
    {
        $client->cases()->get()->each(fn (LegalCase $case) => $this->planCase($case));
    }

    /** Re-plans every upcoming hearing of a practice (after its reminder settings change). */
    public function planOrganization(int $organizationId): int
    {
        $count = 0;
        Hearing::query()
            ->where('organization_id', $organizationId)
            ->where('status', 'scheduled')
            ->whereDate('hearing_date', '>=', now()->subDay()->toDateString())
            ->with('legalCase.organization')
            ->chunkById(200, function ($hearings) use (&$count) {
                foreach ($hearings as $hearing) {
                    $this->plan($hearing);
                    $count++;
                }
            });

        return $count;
    }

    /**
     * Claims due reminders and queues them. A reminder stuck in "queued"
     * (worker died) is claimed again after 30 minutes; Notifier's unique
     * delivery key keeps channels that already got it from a second copy.
     */
    public function dispatchDue(?int $limit = null): int
    {
        $limit ??= (int) config('legalworkspace.reminders.batch_size', 200);
        $now = Carbon::now();

        $ids = HearingReminder::query()
            ->where(fn ($q) => $q->where('status', ReminderStatus::Pending->value)
                ->orWhere(fn ($q) => $q->where('status', ReminderStatus::Queued->value)->where('claimed_at', '<', $now->copy()->subMinutes(30))))
            ->where('remind_at', '<=', $now)
            ->orderBy('remind_at')
            ->limit($limit)
            ->pluck('id');

        $queued = 0;
        foreach ($ids as $id) {
            $claimed = HearingReminder::query()
                ->whereKey($id)
                ->where(fn ($q) => $q->where('status', ReminderStatus::Pending->value)
                    ->orWhere(fn ($q) => $q->where('status', ReminderStatus::Queued->value)->where('claimed_at', '<', $now->copy()->subMinutes(30))))
                ->update(['status' => ReminderStatus::Queued->value, 'claimed_at' => $now, 'updated_at' => $now]);
            if ($claimed === 1) {
                SendHearingReminder::dispatch($id);
                $queued++;
            }
        }

        return $queued;
    }

    /** Sends one claimed reminder (called by the SendHearingReminder job). */
    public function deliver(int $reminderId): void
    {
        $reminder = HearingReminder::query()->with(['hearing.legalCase.organization', 'user'])->find($reminderId);
        if ($reminder === null || $reminder->status !== ReminderStatus::Queued) {
            return;
        }

        $reason = $this->invalidReason($reminder);
        if ($reason !== null) {
            $reminder->forceFill(['status' => ReminderStatus::Skipped, 'skip_reason' => $reason])->save();

            return;
        }

        $deliveries = $this->notifier->send($reminder->user, $this->messages->reminder($reminder));
        $reached = collect($deliveries)->contains(fn ($d) => $d->status->reached())
            || $reminder->deliveries()->whereIn('status', ['sent', 'logged', 'delivered'])->exists();

        $reminder->forceFill([
            'status' => $reached ? ReminderStatus::Sent : ReminderStatus::Failed,
            'sent_at' => $reached ? now() : null,
        ])->save();
    }

    /**
     * @return array<string, array<string, mixed>> dedupe key => attributes
     */
    private function desired(Hearing $hearing): array
    {
        $case = $hearing->legalCase;
        if (! $hearing->isScheduled() || $case === null || $case->isArchived() || $case->status === CaseStatus::Closed) {
            return [];
        }

        $settings = $this->settings->for($case->organization);
        $date = $hearing->hearing_date->toDateString();
        $sendAt = Carbon::parse($date.' '.$settings['send_time'], $settings['timezone']);
        $now = Carbon::now();

        $recipients = [];
        foreach ($this->advocateUserIds($hearing, $case) as $userId) {
            foreach ($settings['advocate_days'] as $days) {
                $recipients[] = [$userId, ReminderAudience::Advocate, $days];
            }
        }
        if ($settings['client_reminders']) {
            foreach ($this->clientUserIds($case) as $userId) {
                foreach ($settings['client_days'] as $days) {
                    $recipients[] = [$userId, ReminderAudience::Client, $days];
                }
            }
        }

        $desired = [];
        foreach ($recipients as [$userId, $audience, $days]) {
            $remindAt = $sendAt->copy()->subDays($days)->utc();
            if ($remindAt->lessThanOrEqualTo($now)) {
                continue; // too late for this one: never send a "4 days before" reminder 2 days before
            }
            $desired["h{$hearing->id}:u{$userId}:{$date}:d{$days}"] = [
                'organization_id' => $hearing->organization_id,
                'hearing_id' => $hearing->id,
                'user_id' => $userId,
                'audience' => $audience,
                'days_before' => $days,
                'hearing_date' => $date,
                'remind_at' => $remindAt,
            ];
        }

        return $desired;
    }

    /**
     * Advocate-side recipients: the case's responsible advocate and the
     * hearing's assignee (Phase 08), the assignee only while an active member.
     *
     * @return array<int, int>
     */
    private function advocateUserIds(Hearing $hearing, LegalCase $case): array
    {
        $ids = [(int) $case->advocate_id];
        if ($hearing->assigned_to !== null && (int) $hearing->assigned_to !== (int) $case->advocate_id) {
            $active = DB::table('organization_user')
                ->where('organization_id', $hearing->organization_id)
                ->where('user_id', $hearing->assigned_to)
                ->where('status', 'active')
                ->exists();
            if ($active) {
                $ids[] = (int) $hearing->assigned_to;
            }
        }

        return $ids;
    }

    /** @return array<int, int> users of the case's active, portal-linked clients */
    private function clientUserIds(LegalCase $case): array
    {
        return $case->clients()
            ->whereNull('clients.archived_at')
            ->whereNotNull('clients.user_id')
            ->pluck('clients.user_id')
            ->unique()
            ->values()
            ->all();
    }

    private function invalidReason(HearingReminder $reminder): ?string
    {
        $hearing = $reminder->hearing;
        $case = $hearing?->legalCase;
        $user = $reminder->user;

        return match (true) {
            $hearing === null || $case === null => 'hearing_removed',
            ! $hearing->isScheduled() => 'hearing_'.$hearing->status->value,
            $hearing->hearing_date->toDateString() !== $reminder->hearing_date->toDateString() => 'hearing_moved',
            $case->isArchived() || $case->status === CaseStatus::Closed => 'case_inactive',
            $hearing->hearing_date->toDateString() < now(ReminderSettings::timezone($case->organization))->toDateString() => 'hearing_passed',
            $user === null || $user->status !== UserStatus::Active => 'recipient_inactive',
            $reminder->audience === ReminderAudience::Advocate && ! in_array($user->id, $this->advocateUserIds($hearing, $case), true) => 'recipient_changed',
            $reminder->audience === ReminderAudience::Client && ! in_array($user->id, $this->clientUserIds($case), true) => 'recipient_changed',
            default => null,
        };
    }
}
