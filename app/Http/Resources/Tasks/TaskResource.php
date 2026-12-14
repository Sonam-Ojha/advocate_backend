<?php

namespace App\Http\Resources\Tasks;

use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An advocate task. `overdue` uses the practice's "today", passed as
 * `today` on the request attributes by the controller.
 *
 * @mixin Task
 */
class TaskResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Task $task */
        $task = $this->resource;
        $today = (string) ($request->attributes->get('practice_today') ?? now()->toDateString());

        return [
            'uuid' => $task->uuid,
            'title' => $task->title,
            'description' => $task->description,
            'priority' => $task->priority->value,
            'status' => $task->status->value,
            'due_date' => $task->due_date?->toDateString(),
            'due_time' => $task->time(),
            'overdue' => ! $task->status->isDone() && $task->due_date !== null && $task->due_date->toDateString() < $today,
            'case' => $task->relationLoaded('legalCase') && $task->legalCase
                ? ['uuid' => $task->legalCase->uuid, 'title' => $task->legalCase->title, 'case_number' => $task->legalCase->case_number]
                : null,
            'assignee' => $task->relationLoaded('assignee') && $task->assignee
                ? ['uuid' => $task->assignee->uuid, 'name' => $task->assignee->name]
                : null,
            'created_by' => $task->relationLoaded('creator') && $task->creator
                ? ['uuid' => $task->creator->uuid, 'name' => $task->creator->name]
                : null,
            'completed_at' => $task->completed_at?->toIso8601String(),
            'created_at' => $task->created_at?->toIso8601String(),
            'updated_at' => $task->updated_at?->toIso8601String(),
        ];
    }
}
