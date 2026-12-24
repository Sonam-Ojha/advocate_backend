<?php

namespace App\Services\Reminders;

use App\Enums\HearingStatus;
use App\Enums\NotificationCategory;
use App\Enums\OrganizationStatus;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\Hearing;
use App\Models\Organization;
use App\Models\Task;
use App\Models\User;
use App\Services\Hearings\HearingMessages;
use App\Services\Notifications\NotificationMessage;
use App\Services\Notifications\Notifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The advocate's morning summary (2026-12-24): one notification with today's hearings (or, on a day without
 * hearings, the tasks due today) and one asking for the next date of past hearings that still have no outcome.
 * Sent at the practice's local digest time (config legalworkspace.reminders.digest_time), once per user and day: the
 * notifier's dedupe key holds it, so later runs inside the window send nothing new. Recipients follow the hearing
 * reminders: the case's responsible advocate and the hearing's assignee while an active member; a task goes to its
 * assignee, else to whoever created it. Nothing to say, nothing sent.
 */
class DailyDigest
{
    /** Past hearings older than this are left to the hearings list. */
    public const PENDING_DAYS = 30;

    public function __construct(
        private readonly Notifier $notifier,
        private readonly HearingMessages $messages,
    ) {}

    /** Sends the summaries that are due now. Returns how many users got at least one notification. */
    public function sendDue(?Carbon $now = null): int
    {
        if (! config('legalworkspace.reminders.digest_enabled')) {
            return 0;
        }
        $now ??= now();
        $count = 0;
        Organization::query()
            ->where('status', OrganizationStatus::Active->value)
            ->chunkById(200, function ($organizations) use ($now, &$count) {
                foreach ($organizations as $organization) {
                    $count += $this->sendFor($organization, $now);
                }
            });

        return $count;
    }

    public function sendFor(Organization $organization, Carbon $now): int
    {
        $timezone = ReminderSettings::timezone($organization);
        $local = $now->copy()->setTimezone($timezone);
        $start = Carbon::parse($local->toDateString().' '.config('legalworkspace.reminders.digest_time'), $timezone);
        $window = max(1, (int) config('legalworkspace.reminders.digest_window_hours'));
        if ($local->lt($start) || $local->gte($start->copy()->addHours($window))) {
            return 0;
        }
        $today = $local->toDateString();

        $items = $this->collect($organization, $today);
        if ($items === []) {
            return 0;
        }

        $users = User::query()->whereIn('id', array_keys($items))->where('status', UserStatus::Active->value)->get()->keyBy('id');
        $count = 0;
        foreach ($items as $userId => $mine) {
            $user = $users->get($userId);
            if ($user === null) {
                continue;
            }
            foreach ($this->messagesFor($organization, $today, $mine) as $message) {
                $this->notifier->send($user, $message);
            }
            $count++;
        }

        return $count;
    }

    /**
     * @return array<int, array{hearings?: list<Hearing>, pending?: list<Hearing>, tasks?: list<Task>}> user id => items
     */
    private function collect(Organization $organization, string $today): array
    {
        $members = DB::table('organization_user')
            ->where('organization_id', $organization->id)
            ->where('status', 'active')
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $hearings = Hearing::query()
            ->with('legalCase')
            ->where('organization_id', $organization->id)
            ->where('status', HearingStatus::Scheduled->value)
            ->whereDate('hearing_date', '>=', Carbon::parse($today)->subDays(self::PENDING_DAYS)->toDateString())
            ->whereDate('hearing_date', '<=', $today)
            ->whereHas('legalCase', fn (Builder $c) => $c->whereNull('cases.archived_at'))
            ->orderBy('hearing_date')
            ->orderByRaw('CASE WHEN hearing_time IS NULL THEN 1 ELSE 0 END')
            ->orderBy('hearing_time')
            ->orderBy('id')
            ->get();

        $items = [];
        foreach ($hearings as $hearing) {
            $bucket = $hearing->hearing_date->toDateString() === $today ? 'hearings' : 'pending';
            $ids = [(int) $hearing->legalCase->advocate_id];
            if ($hearing->assigned_to !== null && in_array((int) $hearing->assigned_to, $members, true)) {
                $ids[] = (int) $hearing->assigned_to;
            }
            foreach (array_unique($ids) as $id) {
                $items[$id][$bucket][] = $hearing;
            }
        }

        $tasks = Task::query()
            ->where('organization_id', $organization->id)
            ->where('status', '!=', TaskStatus::Completed->value)
            ->whereDate('due_date', $today)
            ->orderByRaw('CASE WHEN due_time IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_time')
            ->orderBy('id')
            ->get();
        foreach ($tasks as $task) {
            $id = (int) ($task->assigned_to ?? $task->created_by);
            if ($id > 0) {
                $items[$id]['tasks'][] = $task;
            }
        }

        return $items;
    }

    /**
     * @param  array{hearings?: list<Hearing>, pending?: list<Hearing>, tasks?: list<Task>}  $mine
     * @return list<NotificationMessage>
     */
    private function messagesFor(Organization $organization, string $today, array $mine): array
    {
        $hearings = $mine['hearings'] ?? [];
        $pending = $mine['pending'] ?? [];
        $tasks = $mine['tasks'] ?? [];
        $digest = ['type' => 'daily_digest'];
        $messages = [];

        if ($hearings !== []) {
            $messages[] = new NotificationMessage(
                NotificationCategory::HearingReminders,
                $tasks === [] ? 'hearings.digest' : 'hearings.digest_tasks',
                [
                    'count' => (string) count($hearings),
                    'first' => (string) $hearings[0]->legalCase->title,
                    'details' => $this->messages->details($hearings[0]),
                    'tasks' => (string) count($tasks),
                ],
                "digest:{$organization->id}:{$today}",
                $digest,
                $organization->id,
            );
        } elseif ($tasks !== []) {
            $messages[] = new NotificationMessage(
                NotificationCategory::HearingReminders,
                'hearings.digest_tasks_only',
                ['count' => (string) count($tasks), 'first' => (string) $tasks[0]->title],
                "digest:{$organization->id}:{$today}",
                $digest,
                $organization->id,
            );
        }

        if ($pending !== []) {
            $oldest = $pending[0];
            $messages[] = new NotificationMessage(
                NotificationCategory::HearingReminders,
                'hearings.outcome_pending',
                [
                    'count' => (string) count($pending),
                    'first' => (string) $oldest->legalCase->title,
                    'date' => $oldest->hearing_date->format('d/m/Y'),
                ],
                "outcome-pending:{$organization->id}:{$today}",
                // One hearing opens it (the next date is a tap away); several open the dashboard list.
                count($pending) === 1
                    ? ['type' => 'hearing', 'hearing' => (string) $oldest->uuid, 'case' => (string) $oldest->legalCase->uuid]
                    : $digest,
                $organization->id,
            );
        }

        return $messages;
    }
}
