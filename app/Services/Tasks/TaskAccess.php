<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Services\Practice\PracticeContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Task permissions: tasks belong to the practice; members with practice.view_all see
 * all of them, other members only tasks they created or that are assigned to
 * them. Clients never see tasks. Out of scope = 404.
 */
class TaskAccess
{
    /** @return Builder<Task> */
    public function tasks(PracticeContext $context): Builder
    {
        return Task::query()
            ->where('tasks.organization_id', $context->organization->id)
            ->when(! $context->seesWholePractice(), fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('tasks.assigned_to', $context->user->id)
                ->orWhere('tasks.created_by', $context->user->id)));
    }

    public function find(PracticeContext $context, string $uuid): Task
    {
        return $this->tasks($context)->where('tasks.uuid', $uuid)->firstOrFail();
    }
}
