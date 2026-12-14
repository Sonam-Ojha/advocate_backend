<?php

namespace App\Services\Search\Providers;

use App\Enums\TaskStatus;
use App\Models\Task;
use App\Services\Preferences\Capabilities;
use App\Services\Search\BaseProvider;
use App\Services\Tasks\TaskAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Tasks (TaskAccess: practice.view_all sees all, others what they created or were given). Open ones first. */
class TaskSearch extends BaseProvider
{
    public function __construct(private readonly TaskAccess $tasks) {}

    public function type(): string
    {
        return 'tasks';
    }

    public function available(Capabilities $can): bool
    {
        return $can->practice !== null;
    }

    public function query(Capabilities $can, string $term): Builder
    {
        return $this->tasks->tasks($can->practice)
            ->with('legalCase')
            ->where(fn (Builder $w) => $this->orLike($w, ['tasks.title', 'tasks.description'], $term))
            ->orderByRaw('CASE WHEN tasks.status = ? THEN 1 ELSE 0 END', [TaskStatus::Completed->value])
            ->orderByDesc('tasks.updated_at')
            ->orderByDesc('tasks.id');
    }

    public function item(Model $row, Capabilities $can): array
    {
        /** @var Task $row */
        $case = $row->legalCase;

        return $this->make($row->uuid, (string) $row->title, $case?->title, [
            'status' => $row->status->value,
            'priority' => $row->priority->value,
            'due_date' => $row->due_date?->toDateString(),
            'case' => $case ? ['uuid' => $case->uuid, 'title' => $case->title] : null,
        ], ['type' => 'task', 'task' => $row->uuid]);
    }
}
