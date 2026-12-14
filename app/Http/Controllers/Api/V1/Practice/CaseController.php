<?php

namespace App\Http\Controllers\Api\V1\Practice;

use App\Enums\CaseActivityType;
use App\Enums\CaseCategory;
use App\Enums\CasePriority;
use App\Enums\CaseStatus;
use App\Enums\ChamberPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Practice\CaseRequest;
use App\Http\Resources\Practice\CaseResource;
use App\Models\Client;
use App\Models\LegalCase;
use App\Services\Documents\DocumentAccess;
use App\Services\Hearings\HearingSchedule;
use App\Services\Practice\AdvocateStatistics;
use App\Services\Practice\CaseActivityLogger;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use App\Services\Reminders\HearingReminders;
use App\Services\Tasks\TaskAccess;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Case management for advocates. Every query goes through PracticeAccess
 * (organization + responsible-advocate scope); out-of-scope uuids are 404.
 */
class CaseController extends Controller
{
    public function __construct(
        private readonly PracticeAccess $access,
        private readonly CaseActivityLogger $activity,
        private readonly AdvocateStatistics $statistics,
        private readonly DocumentAccess $documents,
        private readonly HearingSchedule $hearings,
        private readonly HearingReminders $reminders,
        private readonly TaskAccess $tasks,
    ) {}

    /**
     * GET /api/v1/cases
     * q (title, case no., CNR, parties, court), status, priority, category,
     * client (uuid), hearing=today|week|upcoming|overdue|none,
     * state=active|archived|all, sort=hearing|recent|title|created, page, per_page.
     */
    public function index(Request $request): JsonResponse
    {
        $context = $this->access->context($request->user());
        $today = $this->today($context);
        $q = trim((string) $request->query('q', ''));
        $state = (string) $request->query('state', 'active');
        $status = CaseStatus::tryFrom((string) $request->query('status', ''));
        $priority = CasePriority::tryFrom((string) $request->query('priority', ''));
        $category = CaseCategory::tryFrom((string) $request->query('category', ''));
        $client = (string) $request->query('client', '');
        $hearing = (string) $request->query('hearing', '');
        $sort = (string) $request->query('sort', 'hearing');

        $query = $this->access->cases($context)
            ->with(['clients', 'advocate'])
            ->when($q !== '', fn (Builder $query) => Like::any($query, [
                'cases.title', 'cases.case_number', 'cases.cnr_number', 'cases.petitioner',
                'cases.respondent', 'cases.court_name', 'cases.case_type',
            ], $q))
            ->when($state === 'active', fn (Builder $q) => $q->whereNull('cases.archived_at'))
            ->when($state === 'archived', fn (Builder $q) => $q->whereNotNull('cases.archived_at'))
            ->when($status, fn (Builder $q) => $q->where('cases.status', $status->value))
            ->when($priority, fn (Builder $q) => $q->where('cases.priority', $priority->value))
            ->when($category, fn (Builder $q) => $q->where('cases.category', $category->value))
            ->when($client !== '', fn (Builder $q) => $q->whereHas('clients', fn (Builder $c) => $c->where('clients.uuid', $client)))
            ->when($hearing === 'today', fn (Builder $q) => $q->whereDate('cases.next_hearing_date', '=', $today))
            ->when($hearing === 'week', fn (Builder $q) => $q->whereDate('cases.next_hearing_date', '>=', $today)
                ->whereDate('cases.next_hearing_date', '<=', now($this->timezone($context))->addDays(7)->toDateString()))
            ->when($hearing === 'upcoming', fn (Builder $q) => $q->whereDate('cases.next_hearing_date', '>=', $today))
            ->when($hearing === 'overdue', fn (Builder $q) => $q->whereDate('cases.next_hearing_date', '<', $today)->where('cases.status', '!=', CaseStatus::Closed->value))
            ->when($hearing === 'none', fn (Builder $q) => $q->whereNull('cases.next_hearing_date'));

        match ($sort) {
            'recent' => $query->orderByDesc('cases.updated_at'),
            'title' => $query->orderBy('cases.title'),
            'created' => $query->orderByDesc('cases.created_at'),
            // Soonest hearing first; cases without a date last.
            default => $query->orderByRaw('CASE WHEN cases.next_hearing_date IS NULL THEN 1 ELSE 0 END')
                ->orderBy('cases.next_hearing_date')
                ->orderByDesc('cases.updated_at'),
        };
        $query->orderByDesc('cases.id');

        $page = $query->paginate(Paginated::perPage($request))->withQueryString();

        return ApiResponse::success(Paginated::make($page, fn (LegalCase $case) => CaseResource::make($case)->resolve($request)));
    }

    /** POST /api/v1/cases */
    public function store(CaseRequest $request): JsonResponse
    {
        $context = $this->access->contextWith($request->user(), ChamberPermission::ManageCases);
        $data = $request->validated();
        $clients = $this->resolveClients($context, $data['client_ids'], []);

        $case = DB::transaction(function () use ($context, $data, $clients) {
            // next_hearing_date is a cache of the hearings list (Phase 07): it becomes a scheduled hearing below.
            $case = new LegalCase(collect($data)->except(['client_ids', 'acts', 'next_hearing_date'])->all());
            $case->organization_id = $context->organization->id;
            $case->advocate_id = $context->user->id;
            $case->status ??= CaseStatus::Active;
            $case->priority ??= CasePriority::Normal;
            $case->save();

            $case->clients()->sync($clients->pluck('id')->all());
            $this->syncActs($case, $data['acts'] ?? []);
            $this->activity->log($case, CaseActivityType::Created, $context->user);

            return $case;
        });

        if (! empty($data['next_hearing_date'])) {
            $this->hearings->create($case, ['hearing_date' => $data['next_hearing_date']], $context->user);
        }
        $this->statistics->refresh($context->user->id);

        return ApiResponse::success($this->detail($case, $request), __('practice.case_created'), 201);
    }

    /** GET /api/v1/cases/{case} */
    public function show(Request $request, string $case): JsonResponse
    {
        $context = $this->access->context($request->user());

        return ApiResponse::success($this->detail($this->access->findCase($context, $case), $request));
    }

    /** PATCH /api/v1/cases/{case} */
    public function update(CaseRequest $request, string $case): JsonResponse
    {
        $context = $this->access->contextWith($request->user(), ChamberPermission::ManageCases);
        $record = $this->access->findCase($context, $case);
        if ($record->isArchived()) {
            ApiAbort::with(__('practice.case_archived'), 'case_archived', 409);
        }

        $data = $request->validated();
        $current = $record->clients()->pluck('clients.id')->all();
        $clients = array_key_exists('client_ids', $data) ? $this->resolveClients($context, $data['client_ids'], $current) : null;

        DB::transaction(function () use ($record, $data, $clients, $current, $context) {
            $before = $record->getOriginal();
            $record->fill(collect($data)->except(['client_ids', 'acts', 'next_hearing_date'])->all());
            $fieldsChanged = $record->isDirty();
            $record->save();
            if ($fieldsChanged) {
                $this->activity->logChanges($record, $before, $context->user);
            }

            $actsChanged = array_key_exists('acts', $data) && $this->actsDiffer($record, $data['acts'] ?? []);
            if ($actsChanged) {
                $this->syncActs($record, $data['acts'] ?? []);
                $this->activity->log($record, CaseActivityType::Updated, $context->user, ['fields' => ['acts']]);
            }

            $clientsChanged = false;
            if ($clients !== null) {
                $ids = $clients->pluck('id')->all();
                $added = array_values(array_diff($ids, $current));
                $removed = array_values(array_diff($current, $ids));
                $clientsChanged = $added !== [] || $removed !== [];
                $record->clients()->sync($ids);
                foreach ($clients->whereIn('id', $added) as $client) {
                    $this->activity->log($record, CaseActivityType::ClientLinked, $context->user, ['client' => $client->name]);
                }
                foreach (Client::query()->whereIn('id', $removed)->get() as $client) {
                    $this->activity->log($record, CaseActivityType::ClientUnlinked, $context->user, ['client' => $client->name]);
                }
            }

            if (! $fieldsChanged && ($actsChanged || $clientsChanged)) {
                $record->touch();
            }
        });

        // The form's "next hearing date" moves, schedules or cancels the next hearing (Phase 07).
        if (array_key_exists('next_hearing_date', $data) && $record->next_hearing_date?->toDateString() !== $data['next_hearing_date']) {
            $this->hearings->setNextDateFromCase($record, $data['next_hearing_date'], $context->user);
        }
        // Status (closed), clients linked or unlinked: re-plan the hearing reminders.
        $this->reminders->planCase($record);
        $this->statistics->refresh($record->advocate_id);

        return ApiResponse::success($this->detail($record, $request), __('practice.case_updated'));
    }

    /** POST /api/v1/cases/{case}/archive — hides the case from lists and the client portal. */
    public function archive(Request $request, string $case): JsonResponse
    {
        $context = $this->access->contextWith($request->user(), ChamberPermission::ManageCases);
        $record = $this->access->findCase($context, $case);

        if (! $record->isArchived()) {
            $record->forceFill(['archived_at' => now()])->save();
            $this->activity->log($record, CaseActivityType::Archived, $context->user);
            $this->reminders->planCase($record);
            $this->statistics->refresh($record->advocate_id);
        }

        return ApiResponse::success($this->detail($record, $request), __('practice.case_archived_done'));
    }

    /** POST /api/v1/cases/{case}/restore */
    public function restore(Request $request, string $case): JsonResponse
    {
        $context = $this->access->contextWith($request->user(), ChamberPermission::ManageCases);
        $record = $this->access->findCase($context, $case);

        if ($record->isArchived()) {
            $record->forceFill(['archived_at' => null])->save();
            $this->activity->log($record, CaseActivityType::Restored, $context->user);
            $this->reminders->planCase($record);
            $this->statistics->refresh($record->advocate_id);
        }

        return ApiResponse::success($this->detail($record, $request), __('practice.case_restored'));
    }

    /**
     * Client uuids → client records in the advocate's scope. Newly added
     * clients must not be archived; clients already on the case may stay.
     *
     * @param  array<int, string>  $uuids
     * @param  array<int, int>  $current  ids already linked to the case
     * @return Collection<int, Client>
     */
    private function resolveClients(PracticeContext $context, array $uuids, array $current): Collection
    {
        $clients = $this->access->clients($context)->whereIn('clients.uuid', $uuids)->get();

        $errors = [];
        foreach ($uuids as $i => $uuid) {
            $client = $clients->firstWhere('uuid', $uuid);
            if ($client === null) {
                $errors["client_ids.{$i}"] = [__('practice.validation.client_unknown')];
            } elseif ($client->isArchived() && ! in_array($client->id, $current, true)) {
                $errors["client_ids.{$i}"] = [__('practice.validation.client_archived')];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $clients;
    }

    /**
     * @param  array<int, array{act: string, sections?: string|null}>  $acts
     */
    private function syncActs(LegalCase $case, array $acts): void
    {
        $case->acts()->delete();
        foreach (array_values($acts) as $position => $act) {
            $case->acts()->create([
                'act' => trim($act['act']),
                'sections' => isset($act['sections']) && trim((string) $act['sections']) !== '' ? trim((string) $act['sections']) : null,
                'position' => $position,
            ]);
        }
    }

    /**
     * @param  array<int, array{act: string, sections?: string|null}>  $acts
     */
    private function actsDiffer(LegalCase $case, array $acts): bool
    {
        $current = $case->acts()->get()->map(fn ($a) => [$a->act, $a->sections])->all();
        $next = array_map(fn ($a) => [trim($a['act']), isset($a['sections']) && trim((string) $a['sections']) !== '' ? trim((string) $a['sections']) : null], array_values($acts));

        return $current !== $next;
    }

    private function timezone(PracticeContext $context): string
    {
        return $context->organization->timezone ?: (string) config('legalworkspace.practice.default_timezone');
    }

    private function today(PracticeContext $context): string
    {
        return now($this->timezone($context))->toDateString();
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(LegalCase $case, Request $request): array
    {
        $case->load(['clients', 'acts', 'advocate', 'team']);

        return [
            'case' => CaseResource::make($case)->resolve($request),
            'counts' => [
                'notes' => $case->notes()->count(),
                'timeline' => $case->activities()->count(),
                // Documents this advocate can open on the case (restricted ones only for their uploader / owners / admins).
                'documents' => $this->documents->documents($this->access->context($request->user()))->where('documents.case_id', $case->id)->whereNull('documents.archived_at')->count(),
                // Phase 07.
                'hearings' => $case->hearings()->count(),
                'tasks' => $this->tasks->tasks($this->access->context($request->user()))->where('tasks.case_id', $case->id)->where('tasks.status', '!=', 'completed')->count(),
            ],
        ];
    }
}
