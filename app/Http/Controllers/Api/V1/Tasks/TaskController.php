<?php

namespace App\Http\Controllers\Api\V1\Tasks;

use App\Enums\ChamberPermission;
use App\Enums\MembershipStatus;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tasks\TaskRequest;
use App\Http\Resources\Tasks\TaskResource;
use App\Models\Task;
use App\Models\User;
use App\Services\Chambers\ChamberAssignments;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use App\Services\Tasks\TaskAccess;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Advocate tasks (Phase 07): priorities, deadlines, optional case, assignee.
 * Scope: TaskAccess (practice.view_all: the whole practice; others: tasks
 * they created or were given). Giving a task to someone else needs
 * work.assign (Phase 08). Clients have no task endpoints.
 */
class TaskController extends Controller
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly TaskAccess $access,
        private readonly ChamberAssignments $assignments,
    ) {}

    /**
     * GET /api/v1/tasks
     * q, status=open|in_progress|completed|active (default active = not completed)|all, priority,
     * case (uuid), assigned=me|all, due=today|week|overdue|upcoming|none,
     * from + to (Y-m-d, calendar: tasks due in the range, unpaginated),
     * sort=due|priority|recent, page, per_page.
     */
    public function index(Request $request): JsonResponse
    {
        $context = $this->context($request);
        $today = $this->practice->today($context);
        $weekEnd = Carbon::parse($today)->addDays(7)->toDateString();
        $q = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', 'active');
        $priority = TaskPriority::tryFrom((string) $request->query('priority', ''));
        $case = (string) $request->query('case', '');
        $due = (string) $request->query('due', '');

        $query = $this->access->tasks($context)
            ->with(['legalCase', 'assignee', 'creator'])
            ->when($q !== '', fn (Builder $query) => Like::any($query, ['tasks.title', 'tasks.description'], $q))
            ->when($status === 'active', fn (Builder $q) => $q->where('tasks.status', '!=', TaskStatus::Completed->value))
            ->when(TaskStatus::tryFrom($status), fn (Builder $q, TaskStatus $s) => $q->where('tasks.status', $s->value))
            ->when($priority, fn (Builder $q) => $q->where('tasks.priority', $priority->value))
            ->when($case !== '', fn (Builder $q) => $q->whereHas('legalCase', fn (Builder $c) => $c->where('cases.uuid', $case)))
            ->when($request->query('assigned') === 'me', fn (Builder $q) => $q->where('tasks.assigned_to', $context->user->id))
            ->when($due === 'today', fn (Builder $q) => $q->whereDate('tasks.due_date', '=', $today))
            ->when($due === 'week', fn (Builder $q) => $q->whereDate('tasks.due_date', '>=', $today)->whereDate('tasks.due_date', '<=', $weekEnd))
            ->when($due === 'upcoming', fn (Builder $q) => $q->whereDate('tasks.due_date', '>=', $today))
            ->when($due === 'overdue', fn (Builder $q) => $q->whereDate('tasks.due_date', '<', $today)->where('tasks.status', '!=', TaskStatus::Completed->value))
            ->when($due === 'none', fn (Builder $q) => $q->whereNull('tasks.due_date'));

        if ($request->filled('from') || $request->filled('to')) {
            [$from, $to] = $this->range($request);
            $items = $query->whereDate('tasks.due_date', '>=', $from)->whereDate('tasks.due_date', '<=', $to)
                ->orderBy('tasks.due_date')->orderBy('tasks.due_time')->orderBy('tasks.id')->limit(1000)->get();

            return ApiResponse::success(['from' => $from, 'to' => $to, 'items' => $this->map($items->all(), $request)]);
        }

        match ((string) $request->query('sort', 'due')) {
            'priority' => $query->orderByRaw("CASE tasks.priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END")
                ->orderByRaw('CASE WHEN tasks.due_date IS NULL THEN 1 ELSE 0 END')->orderBy('tasks.due_date'),
            'recent' => $query->orderByDesc('tasks.updated_at'),
            // Open work first, then soonest deadline, undated last, urgent before low on the same day.
            default => $query->orderByRaw("CASE WHEN tasks.status = 'completed' THEN 1 ELSE 0 END")
                ->orderByRaw('CASE WHEN tasks.due_date IS NULL THEN 1 ELSE 0 END')
                ->orderBy('tasks.due_date')
                ->orderByRaw('CASE WHEN tasks.due_time IS NULL THEN 1 ELSE 0 END')
                ->orderBy('tasks.due_time')
                ->orderByRaw("CASE tasks.priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END"),
        };
        $query->orderByDesc('tasks.id');

        $page = $query->paginate(Paginated::perPage($request))->withQueryString();

        return ApiResponse::success(Paginated::make($page, fn (Task $task) => TaskResource::make($task)->resolve($request)));
    }

    /** POST /api/v1/tasks */
    public function store(TaskRequest $request): JsonResponse
    {
        $context = $this->context($request);
        $data = $request->validated();

        $task = new Task(collect($data)->only(['title', 'description', 'priority', 'due_date', 'due_time'])->all());
        $task->organization_id = $context->organization->id;
        $task->created_by = $context->user->id;
        $task->status = TaskStatus::Open;
        $this->applyLinks($task, $data, $context);
        $this->checkDue($task);
        $task->save();
        $this->assignments->taskAssigned($context, $task, null);

        return ApiResponse::success(['task' => $this->detail($task, $request)], __('tasks.created'), 201);
    }

    /** GET /api/v1/tasks/{task} */
    public function show(Request $request, string $task): JsonResponse
    {
        $context = $this->context($request);

        return ApiResponse::success(['task' => $this->detail($this->access->find($context, $task), $request)]);
    }

    /** PATCH /api/v1/tasks/{task} */
    public function update(TaskRequest $request, string $task): JsonResponse
    {
        $context = $this->context($request);
        $record = $this->access->find($context, $task);
        $data = $request->validated();
        $previousAssignee = $record->assigned_to;
        $previousCase = $record->case_id;

        $record->fill(collect($data)->only(['title', 'description', 'priority', 'due_date', 'due_time'])->all());
        if (array_key_exists('due_date', $data) && $data['due_date'] === null && ! array_key_exists('due_time', $data)) {
            $record->due_time = null;
        }
        if (isset($data['status'])) {
            $this->setStatus($record, TaskStatus::from($data['status']), $context->user);
        }
        $this->applyLinks($record, $data, $context);
        $this->checkDue($record);
        $record->save();
        $this->assignments->taskAssigned($context, $record, $previousAssignee);
        if ($record->case_id !== $previousCase && $record->case_id !== null && $record->assigned_to === $previousAssignee) {
            // Same assignee, new case: they join that case's team.
            $this->assignments->addToTeam($record->legalCase()->first(), $record->assignee()->first(), $context->user);
        }

        return ApiResponse::success(['task' => $this->detail($record, $request)], __('tasks.updated'));
    }

    /** POST /api/v1/tasks/{task}/complete */
    public function complete(Request $request, string $task): JsonResponse
    {
        $context = $this->context($request);
        $record = $this->access->find($context, $task);
        $this->setStatus($record, TaskStatus::Completed, $context->user);
        $record->save();

        return ApiResponse::success(['task' => $this->detail($record, $request)], __('tasks.completed'));
    }

    /** POST /api/v1/tasks/{task}/reopen */
    public function reopen(Request $request, string $task): JsonResponse
    {
        $context = $this->context($request);
        $record = $this->access->find($context, $task);
        $this->setStatus($record, TaskStatus::Open, $context->user);
        $record->save();

        return ApiResponse::success(['task' => $this->detail($record, $request)], __('tasks.reopened'));
    }

    /** DELETE /api/v1/tasks/{task} */
    public function destroy(Request $request, string $task): JsonResponse
    {
        $context = $this->context($request);
        $this->access->find($context, $task)->delete();

        return ApiResponse::success(null, __('tasks.deleted'));
    }

    /**
     * GET /api/v1/practice/members — people work can be assigned to: every
     * active member for callers with work.assign, otherwise yourself.
     */
    public function members(Request $request): JsonResponse
    {
        $context = $this->context($request);
        $members = $context->can(ChamberPermission::AssignWork)
            ? $context->organization->members()->wherePivot('status', MembershipStatus::Active->value)->orderBy('users.name')->get()
            : $context->organization->members()->where('users.id', $context->user->id)->get();

        return ApiResponse::success(['items' => $members->map(fn (User $user) => [
            'uuid' => $user->uuid,
            'name' => $user->name,
            'role' => $user->pivot->role,
            'me' => $user->id === $context->user->id,
        ])->values()->all()]);
    }

    private function context(Request $request): PracticeContext
    {
        $context = $this->practice->context($request->user());
        $request->attributes->set('practice_today', $this->practice->today($context));

        return $context;
    }

    private function setStatus(Task $task, TaskStatus $status, User $actor): void
    {
        $task->status = $status;
        $task->completed_at = $status->isDone() ? ($task->completed_at ?? now()) : null;
        $task->completed_by = $status->isDone() ? ($task->completed_by ?? $actor->id) : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applyLinks(Task $task, array $data, PracticeContext $context): void
    {
        $errors = [];
        if (array_key_exists('case_id', $data)) {
            if ($data['case_id'] === null) {
                $task->case_id = null;
            } else {
                $case = $this->practice->cases($context)->where('cases.uuid', $data['case_id'])->first();
                $case === null ? $errors['case_id'] = [__('tasks.validation.case_unknown')] : $task->case_id = $case->id;
            }
        }
        if (array_key_exists('assigned_to', $data) && $data['assigned_to'] !== null) {
            $user = $context->organization->members()
                ->wherePivot('status', MembershipStatus::Active->value)
                ->where('users.uuid', $data['assigned_to'])
                ->first();
            if ($user === null) {
                $errors['assigned_to'] = [__('tasks.validation.assignee_unknown')];
            } elseif ($user->id !== $context->user->id && $user->id !== $task->assigned_to) {
                $this->practice->authorize($context, ChamberPermission::AssignWork);
                $task->assigned_to = $user->id;
            } else {
                $task->assigned_to = $user->id;
            }
        } elseif ($task->assigned_to === null) {
            $task->assigned_to = $context->user->id;
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function checkDue(Task $task): void
    {
        if ($task->due_time !== null && $task->due_date === null) {
            throw ValidationException::withMessages(['due_time' => [__('tasks.validation.time_needs_date')]]);
        }
    }

    /** @return array{0: string, 1: string} */
    private function range(Request $request): array
    {
        $from = (string) $request->query('from', '');
        $to = (string) $request->query('to', '');
        $valid = fn (string $v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && Carbon::createFromFormat('!Y-m-d', $v)?->format('Y-m-d') === $v;
        if (! $valid($from) || ! $valid($to) || $to < $from
            || Carbon::parse($from)->diffInDays(Carbon::parse($to)) > (int) config('legalworkspace.tasks.calendar_max_days', 62)) {
            throw ValidationException::withMessages(['to' => [__('hearings.validation.range')]]);
        }

        return [$from, $to];
    }

    /**
     * @param  array<int, Task>  $tasks
     * @return array<int, array<string, mixed>>
     */
    private function map(array $tasks, Request $request): array
    {
        return array_map(fn (Task $task) => TaskResource::make($task)->resolve($request), $tasks);
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Task $task, Request $request): array
    {
        $task->load(['legalCase', 'assignee', 'creator']);

        return TaskResource::make($task)->resolve($request);
    }
}
