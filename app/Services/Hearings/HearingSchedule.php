<?php

namespace App\Services\Hearings;

use App\Enums\CaseActivityType;
use App\Enums\HearingStatus;
use App\Models\Hearing;
use App\Models\LegalCase;
use App\Models\User;
use App\Services\Notifications\Notifier;
use App\Services\Practice\CaseActivityLogger;
use App\Services\Reminders\HearingReminders;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * All hearing changes go through here, so the case timeline, the cached
 * cases.next_hearing_date, the reminders and the client updates stay in step.
 */
class HearingSchedule
{
    /** Fields compared to decide whether a change moves the hearing. */
    private const WHEN = ['hearing_date', 'hearing_time'];

    public function __construct(
        private readonly CaseActivityLogger $activity,
        private readonly HearingReminders $reminders,
        private readonly HearingMessages $messages,
        private readonly Notifier $notifier,
    ) {}

    /**
     * @param  array<string, mixed>  $data  hearing_date, hearing_time, court_name, courtroom, judge_name, purpose, notes
     */
    public function create(LegalCase $case, array $data, User $actor, ?Hearing $previous = null, bool $notifyClients = true): Hearing
    {
        $hearing = DB::transaction(function () use ($case, $data, $actor, $previous) {
            $hearing = new Hearing($data);
            $hearing->court_name ??= $case->court_name;
            $hearing->judge_name ??= $case->judge_name;
            $hearing->organization_id = $case->organization_id;
            $hearing->case_id = $case->id;
            $hearing->status = HearingStatus::Scheduled;
            $hearing->previous_hearing_id = $previous?->id;
            $hearing->created_by = $actor->id;
            $hearing->updated_by = $actor->id;
            $hearing->save();

            if ($previous === null) {
                $this->activity->log($case, CaseActivityType::HearingScheduled, $actor, array_filter([
                    'date' => $hearing->hearing_date->toDateString(),
                    'time' => $hearing->time(),
                    'purpose' => $hearing->purpose,
                ]));
            }
            $this->syncCase($case);

            return $hearing;
        });

        $hearing->setRelation('legalCase', $case);
        $this->reminders->plan($hearing);
        if ($notifyClients && $previous === null) {
            $this->notifyClients($hearing, 'scheduled', "hearing:{$hearing->id}:scheduled");
        }

        return $hearing;
    }

    /**
     * Edits a scheduled hearing. A new date or time re-plans its reminders and tells the clients.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Hearing $hearing, array $data, User $actor): Hearing
    {
        $case = $hearing->legalCase;
        $before = ['date' => $hearing->hearing_date->toDateString(), 'time' => $hearing->time()];

        $moved = DB::transaction(function () use ($hearing, $data, $actor, $case, $before) {
            $hearing->fill($data);
            $moved = $hearing->isDirty(self::WHEN);
            $hearing->updated_by = $actor->id;
            $hearing->save();

            if ($moved) {
                // Same {from, to} shape as the Phase 05 case-field entry.
                $this->activity->log($case, CaseActivityType::HearingDateChanged, $actor, [
                    'from' => $before['date'],
                    'to' => $hearing->hearing_date->toDateString(),
                ]);
            }
            $this->syncCase($case);

            return $moved;
        });

        $this->reminders->plan($hearing);
        if ($moved) {
            $this->notifyClients($hearing, 'rescheduled', "hearing:{$hearing->id}:moved:{$hearing->hearing_date->toDateString()}:{$hearing->time()}", [
                'from' => trim(Carbon::parse($before['date'])->format('d/m/Y').' '.($before['time'] ?? '')),
            ]);
        }

        return $hearing;
    }

    /**
     * Records what happened at a scheduled hearing. Adjourned (or held with a
     * next date) creates the next hearing, linked to this one.
     *
     * @param  array<string, mixed>|null  $next  hearing_date, hearing_time, purpose, courtroom
     */
    public function recordOutcome(Hearing $hearing, HearingStatus $status, ?string $outcome, ?string $reason, ?array $next, User $actor): Hearing
    {
        $case = $hearing->legalCase;

        $nextHearing = DB::transaction(function () use ($hearing, $status, $outcome, $reason, $next, $actor, $case) {
            $hearing->forceFill([
                'status' => $status,
                'outcome' => $outcome,
                'adjournment_reason' => $status === HearingStatus::Adjourned ? $reason : null,
                'outcome_recorded_at' => now(),
                'updated_by' => $actor->id,
            ])->save();

            $nextHearing = null;
            if ($next !== null && $status !== HearingStatus::Cancelled) {
                $nextHearing = $this->create($case, [
                    'court_name' => $hearing->court_name,
                    'courtroom' => $hearing->courtroom,
                    'judge_name' => $hearing->judge_name,
                    ...$next,
                ], $actor, $hearing, notifyClients: false);
            }

            $date = $hearing->hearing_date->toDateString();
            match ($status) {
                HearingStatus::Held => $this->activity->log($case, CaseActivityType::HearingHeld, $actor, array_filter([
                    'date' => $date, 'next_date' => $nextHearing?->hearing_date->toDateString(),
                ])),
                HearingStatus::Adjourned => $this->activity->log($case, CaseActivityType::HearingAdjourned, $actor, array_filter([
                    'date' => $date, 'next_date' => $nextHearing?->hearing_date->toDateString(), 'reason' => $reason,
                ])),
                HearingStatus::Cancelled => $this->activity->log($case, CaseActivityType::HearingCancelled, $actor, ['date' => $date]),
                default => null,
            };
            $this->syncCase($case);

            return $nextHearing;
        });

        $this->reminders->plan($hearing);

        if ($status === HearingStatus::Adjourned) {
            $nextHearing
                ? $this->notifyClients($nextHearing, 'adjourned', "hearing:{$hearing->id}:adjourned", ['from' => $hearing->hearing_date->format('d/m/Y')])
                : $this->notifyClients($hearing, 'adjourned_no_date', "hearing:{$hearing->id}:adjourned");
        } elseif ($status === HearingStatus::Cancelled) {
            $this->notifyClients($hearing, 'cancelled', "hearing:{$hearing->id}:cancelled");
        } elseif ($nextHearing) {
            $this->notifyClients($nextHearing, 'scheduled', "hearing:{$nextHearing->id}:scheduled");
        }

        return $hearing;
    }

    /**
     * The case form's "next hearing date" (Phase 05 field) edits the hearing
     * list: a date moves the next scheduled hearing (or schedules one), an
     * empty value cancels it.
     */
    public function setNextDateFromCase(LegalCase $case, ?string $date, User $actor): void
    {
        $next = $this->nextScheduled($case);

        if ($date === null) {
            if ($next !== null) {
                $this->recordOutcome($next->setRelation('legalCase', $case), HearingStatus::Cancelled, null, null, null, $actor);
            }

            return;
        }

        if ($next === null) {
            $this->create($case, ['hearing_date' => $date], $actor);
        } elseif ($next->hearing_date->toDateString() !== $date) {
            $this->update($next->setRelation('legalCase', $case), ['hearing_date' => $date], $actor);
        }
    }

    /** cases.next_hearing_date = the earliest hearing still scheduled (past ones show as overdue). */
    public function syncCase(LegalCase $case): void
    {
        $date = $this->nextScheduled($case)?->hearing_date?->toDateString();
        if ($case->next_hearing_date?->toDateString() !== $date) {
            LegalCase::query()->whereKey($case->id)->update(['next_hearing_date' => $date]);
            $case->setRawAttributes([...$case->getAttributes(), 'next_hearing_date' => $date], true);
        }
    }

    public function nextScheduled(LegalCase $case): ?Hearing
    {
        return $case->hearings()
            ->where('status', HearingStatus::Scheduled->value)
            ->orderBy('hearing_date')
            ->orderByRaw('CASE WHEN hearing_time IS NULL THEN 1 ELSE 0 END')
            ->orderBy('hearing_time')
            ->orderBy('id')
            ->first();
    }

    /**
     * Tells the case's portal clients (their channel choices for "hearing updates").
     *
     * @param  array<string, string>  $extra
     */
    private function notifyClients(Hearing $hearing, string $event, string $eventKey, array $extra = []): void
    {
        $case = $hearing->legalCase;
        if ($case->isArchived()) {
            return;
        }
        $users = User::query()
            ->whereIn('id', $case->clients()->whereNull('clients.archived_at')->whereNotNull('clients.user_id')->pluck('clients.user_id'))
            ->get();
        foreach ($users as $user) {
            if ($user->isActive()) {
                $this->notifier->send($user, $this->messages->update($hearing, $event, $eventKey, $extra));
            }
        }
    }
}
