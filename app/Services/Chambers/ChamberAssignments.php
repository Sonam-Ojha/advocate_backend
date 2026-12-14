<?php

namespace App\Services\Chambers;

use App\Enums\ChamberActivityType;
use App\Models\Client;
use App\Models\Hearing;
use App\Models\LegalCase;
use App\Models\Task;
use App\Models\User;
use App\Services\Practice\AdvocateStatistics;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use App\Services\Reminders\HearingReminders;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Assigning practice work to members (Phase 08): the responsible advocate of
 * a case or client, the case team, the hearing's assignee and the task's
 * assignee. Assignees must be active members of the same practice. Giving
 * someone a hearing or a case-linked task adds them to the case team, so they
 * can open the case. Every assignment is audited and the new assignee is told
 * (Notifier, category chamber_updates) unless they assigned it to themselves.
 */
class ChamberAssignments
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly ChamberAudit $audit,
        private readonly ChamberNotices $notices,
        private readonly ChamberStatistics $statistics,
        private readonly AdvocateStatistics $advocateStatistics,
        private readonly HearingReminders $reminders,
    ) {}

    /** An active member of the context's practice, else a validation error on $field. */
    public function member(PracticeContext $context, string $uuid, string $field): User
    {
        $user = $this->practice->activeMember($context, $uuid);
        if ($user === null) {
            throw ValidationException::withMessages([$field => [__('chambers.validation.not_a_member')]]);
        }

        return $user;
    }

    /**
     * Responsible advocate and / or case team.
     *
     * @param  array<int, string>|null  $team  member uuids (null = leave the team as it is)
     */
    public function assignCase(PracticeContext $context, LegalCase $case, ?string $advocateUuid, ?array $team): LegalCase
    {
        $advocate = $advocateUuid === null ? null : $this->member($context, $advocateUuid, 'advocate_id');
        $teamUsers = $team === null ? null : collect($team)->unique()->values()
            ->map(fn (string $uuid, int $i) => $this->member($context, $uuid, "team.{$i}"));

        $previousAdvocate = (int) $case->advocate_id;
        $before = $case->team()->pluck('users.id')->map(fn ($id) => (int) $id)->all();

        DB::transaction(function () use ($context, $case, $advocate, $teamUsers, $previousAdvocate) {
            if ($advocate !== null && $advocate->id !== $previousAdvocate) {
                $case->advocate_id = $advocate->id;
                $case->save();
                // The previous advocate stays on the team (keeps the case history), unless an
                // explicit team list is sent below: that list is authoritative.
                $this->addToTeam($case, User::query()->find($previousAdvocate), $context->user);
            }
            if ($teamUsers !== null) {
                $ids = $teamUsers->pluck('id')->reject(fn ($id) => $id === (int) $case->advocate_id)->values()->all();
                $case->team()->sync(collect($ids)->mapWithKeys(fn ($id) => [$id => ['added_by' => $context->user->id]])->all());
            }
            DB::table('case_members')->where('case_id', $case->id)->where('user_id', $case->advocate_id)->delete();
        });

        $after = $case->team()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
        $added = array_values(array_diff($after, $before));
        $removed = array_values(array_diff($before, $after));
        $advocateChanged = (int) $case->advocate_id !== $previousAdvocate;

        if ($advocateChanged || $added !== [] || $removed !== []) {
            $this->audit->log($context->organization, ChamberActivityType::CaseAssigned, $context->user,
                $advocateChanged ? $case->advocate : null, $this->caseSubject($case), array_filter([
                    'advocate' => $advocateChanged ? $case->advocate?->uuid : null,
                    'added' => User::query()->whereIn('id', $added)->pluck('uuid')->all() ?: null,
                    'removed' => User::query()->whereIn('id', $removed)->pluck('uuid')->all() ?: null,
                ]));

            $notify = $advocateChanged ? [...$added, (int) $case->advocate_id] : $added;
            foreach (array_unique($notify) as $userId) {
                $this->tell($context, (int) $userId, 'case_assigned', ['case' => $case->title], "case-assigned:{$case->uuid}:{$userId}:".now()->format('Uu'), ['case' => $case->uuid]);
            }
        }

        if ($advocateChanged) {
            $this->reminders->planCase($case);
            $this->advocateStatistics->refresh($previousAdvocate);
            $this->advocateStatistics->refresh((int) $case->advocate_id);
        }
        $this->statistics->refresh($context->organization);

        return $case->refresh();
    }

    public function assignClient(PracticeContext $context, Client $client, string $advocateUuid): Client
    {
        $advocate = $this->member($context, $advocateUuid, 'advocate_id');
        $previous = (int) $client->advocate_id;
        if ($advocate->id === $previous) {
            return $client;
        }

        $client->advocate_id = $advocate->id;
        $client->save();
        $this->audit->log($context->organization, ChamberActivityType::ClientAssigned, $context->user, $advocate,
            ['type' => 'client', 'uuid' => $client->uuid, 'label' => $client->name]);
        $this->tell($context, $advocate->id, 'client_assigned', ['client' => $client->name], "client-assigned:{$client->uuid}:{$advocate->id}:".now()->format('Uu'), ['client' => $client->uuid]);
        $this->advocateStatistics->refresh($previous);
        $this->advocateStatistics->refresh($advocate->id);
        $this->statistics->refresh($context->organization);

        return $client->refresh();
    }

    /**
     * After a hearing's assignee was set or changed (HearingController):
     * team, audit, notice, reminders.
     */
    public function hearingAssigned(PracticeContext $context, Hearing $hearing, ?int $previous): void
    {
        $assignee = $hearing->assigned_to === null ? null : User::query()->find($hearing->assigned_to);
        if ((int) $hearing->assigned_to === (int) $previous) {
            return;
        }
        $case = $hearing->legalCase;
        if ($assignee !== null && $case !== null) {
            $this->addToTeam($case, $assignee, $context->user);
        }
        $this->audit->log($context->organization, ChamberActivityType::HearingAssigned, $context->user, $assignee,
            ['type' => 'hearing', 'uuid' => $hearing->uuid, 'label' => $case?->title], ['date' => $hearing->hearing_date->toDateString()]);
        if ($assignee !== null) {
            $this->tell($context, $assignee->id, 'hearing_assigned', [
                'case' => (string) $case?->title,
                'date' => $hearing->hearing_date->format('d/m/Y'),
            ], "hearing-assigned:{$hearing->uuid}:{$assignee->id}:".now()->format('Uu'), ['hearing' => $hearing->uuid, 'case' => (string) $case?->uuid]);
        }
        $this->reminders->plan($hearing);
    }

    /** After a task's assignee was set or changed (TaskController). */
    public function taskAssigned(PracticeContext $context, Task $task, ?int $previous): void
    {
        if ($task->assigned_to === null || (int) $task->assigned_to === (int) $previous) {
            return;
        }
        $assignee = User::query()->find($task->assigned_to);
        if ($assignee === null) {
            return;
        }
        if ($task->case_id !== null && ($case = LegalCase::query()->find($task->case_id)) !== null) {
            $this->addToTeam($case, $assignee, $context->user);
        }
        if ($assignee->id === $context->user->id && $previous === null) {
            return; // a member's own new task: nothing to audit or announce
        }
        $this->audit->log($context->organization, ChamberActivityType::TaskAssigned, $context->user, $assignee,
            ['type' => 'task', 'uuid' => $task->uuid, 'label' => $task->title]);
        $this->tell($context, $assignee->id, 'task_assigned', ['task' => $task->title], "task-assigned:{$task->uuid}:{$assignee->id}:".now()->format('Uu'), ['task' => $task->uuid]);
    }

    /** Adds a member to a case team (no-op for the responsible advocate or an existing member). */
    public function addToTeam(LegalCase $case, ?User $user, User $actor): void
    {
        if ($user === null || $user->id === (int) $case->advocate_id) {
            return;
        }
        DB::table('case_members')->insertOrIgnore([
            'case_id' => $case->id,
            'user_id' => $user->id,
            'added_by' => $actor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, string>  $params
     * @param  array<string, string>  $data
     */
    private function tell(PracticeContext $context, int $userId, string $kind, array $params, string $eventKey, array $data): void
    {
        if ($userId === $context->user->id) {
            return;
        }
        $this->notices->send(User::query()->find($userId), $context->organization, $kind, ['name' => $context->user->name, ...$params], $eventKey, $data);
    }

    /** @return array{type: string, uuid: string, label: string} */
    private function caseSubject(LegalCase $case): array
    {
        return ['type' => 'case', 'uuid' => $case->uuid, 'label' => (string) $case->title];
    }
}
