<?php

namespace App\Http\Controllers\Api\V1\Hearings;

use App\Enums\ChamberPermission;
use App\Enums\HearingStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Hearings\HearingOutcomeRequest;
use App\Http\Requests\Hearings\HearingRequest;
use App\Http\Resources\Hearings\HearingResource;
use App\Http\Resources\Hearings\ReminderResource;
use App\Models\Hearing;
use App\Models\LegalCase;
use App\Models\User;
use App\Services\Chambers\ChamberAssignments;
use App\Services\Hearings\HearingAccess;
use App\Services\Hearings\HearingSchedule;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Hearings for advocates (Phase 07). Scope follows the case
 * (HearingAccess → PracticeAccess); out-of-scope uuids are 404.
 */
class HearingController extends Controller
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly HearingAccess $access,
        private readonly HearingSchedule $schedule,
        private readonly ChamberAssignments $assignments,
    ) {}

    /**
     * GET /api/v1/hearings
     *
     * Calendar: from + to (Y-m-d, at most 62 days) → {items, from, to}, every hearing in the range.
     * List: scope=upcoming|past|overdue|all (default upcoming), status, case (uuid), q, page → {items, pagination}.
     */
    public function index(Request $request): JsonResponse
    {
        $context = $this->practice->context($request->user());
        $today = $this->practice->today($context);
        $case = (string) $request->query('case', '');
        $status = HearingStatus::tryFrom((string) $request->query('status', ''));
        $q = trim((string) $request->query('q', ''));

        $query = $this->access->hearings($context)
            ->with(['legalCase', 'assignee'])
            ->whereHas('legalCase', fn (Builder $c) => $c->whereNull('cases.archived_at'))
            ->when($case !== '', fn (Builder $query) => $query->whereHas('legalCase', fn (Builder $c) => $c->where('cases.uuid', $case)))
            ->when($status, fn (Builder $query) => $query->where('hearings.status', $status->value))
            ->when($q !== '', fn (Builder $query) => $query->where(fn (Builder $w) => $w
                ->where(fn (Builder $h) => Like::any($h, ['hearings.court_name', 'hearings.courtroom', 'hearings.purpose'], $q))
                ->orWhereHas('legalCase', fn (Builder $c) => Like::any($c, ['cases.title', 'cases.case_number'], $q))));

        if ($request->filled('from') || $request->filled('to')) {
            $range = $this->range($request);
            $items = $query
                ->whereDate('hearings.hearing_date', '>=', $range[0])
                ->whereDate('hearings.hearing_date', '<=', $range[1])
                ->orderBy('hearings.hearing_date')
                ->orderByRaw('CASE WHEN hearings.hearing_time IS NULL THEN 1 ELSE 0 END')
                ->orderBy('hearings.hearing_time')
                ->orderBy('hearings.id')
                ->limit(1000)
                ->get();

            return ApiResponse::success([
                'from' => $range[0],
                'to' => $range[1],
                'items' => $items->map(fn (Hearing $h) => HearingResource::make($h)->resolve($request))->all(),
            ]);
        }

        $scope = (string) $request->query('scope', 'upcoming');
        match ($scope) {
            'past' => $query->where(fn (Builder $w) => $w->whereDate('hearings.hearing_date', '<', $today)->orWhere('hearings.status', '!=', HearingStatus::Scheduled->value))
                ->orderByDesc('hearings.hearing_date')->orderByDesc('hearings.hearing_time'),
            'overdue' => $query->where('hearings.status', HearingStatus::Scheduled->value)->whereDate('hearings.hearing_date', '<', $today)
                ->orderBy('hearings.hearing_date'),
            'all' => $query->orderByDesc('hearings.hearing_date')->orderByDesc('hearings.hearing_time'),
            default => $query->where('hearings.status', HearingStatus::Scheduled->value)->whereDate('hearings.hearing_date', '>=', $today)
                ->orderBy('hearings.hearing_date')
                ->orderByRaw('CASE WHEN hearings.hearing_time IS NULL THEN 1 ELSE 0 END')
                ->orderBy('hearings.hearing_time'),
        };
        $query->orderBy('hearings.id');

        $page = $query->paginate(Paginated::perPage($request))->withQueryString();

        return ApiResponse::success(Paginated::make($page, fn (Hearing $h) => HearingResource::make($h)->resolve($request)));
    }

    /** GET /api/v1/cases/{case}/hearings — the case's full hearing history, latest first. */
    public function caseIndex(Request $request, string $case): JsonResponse
    {
        $context = $this->practice->context($request->user());
        $record = $this->practice->findCase($context, $case);

        $items = $record->hearings()
            ->with(['previous', 'next', 'assignee'])
            ->orderByDesc('hearing_date')
            ->orderByRaw('CASE WHEN hearing_time IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('hearing_time')
            ->orderByDesc('id')
            ->get()
            ->each(fn (Hearing $h) => $h->setRelation('legalCase', $record));

        return ApiResponse::success([
            'next' => $this->schedule->nextScheduled($record)?->uuid,
            'items' => $items->map(fn (Hearing $h) => HearingResource::make($h)->resolve($request))->all(),
        ]);
    }

    /** POST /api/v1/cases/{case}/hearings */
    public function store(HearingRequest $request, string $case): JsonResponse
    {
        $context = $this->practice->context($request->user());
        $this->practice->authorize($context, ChamberPermission::ManageHearings);
        $record = $this->writableCase($context, $case);
        $data = $request->validated();
        $assignee = $this->assignee($context, $data);

        $hearing = $this->schedule->create($record, collect($data)->except(['outcome', 'adjournment_reason', 'assigned_to'])->all(), $context->user);
        $this->assign($context, $hearing, $assignee);

        return ApiResponse::success(['hearing' => $this->detail($hearing, $request)], __('hearings.created'), 201);
    }

    /** GET /api/v1/hearings/{hearing} */
    public function show(Request $request, string $hearing): JsonResponse
    {
        $context = $this->practice->context($request->user());

        return ApiResponse::success(['hearing' => $this->detail($this->access->find($context, $hearing), $request)]);
    }

    /** PATCH /api/v1/hearings/{hearing} — date and time only while scheduled; outcome text only once recorded. */
    public function update(HearingRequest $request, string $hearing): JsonResponse
    {
        $context = $this->practice->context($request->user());
        $this->practice->authorize($context, ChamberPermission::ManageHearings);
        $record = $this->access->find($context, $hearing);
        $this->writableCase($context, $record->legalCase->uuid);
        $data = $request->validated();
        $assignee = $this->assignee($context, $data);

        if (! $record->isScheduled()) {
            if (array_key_exists('hearing_date', $data) || array_key_exists('hearing_time', $data)) {
                ApiAbort::with(__('hearings.not_scheduled'), 'hearing_not_scheduled', 409);
            }
            $record->forceFill(collect($data)->only(['outcome', 'adjournment_reason', 'notes', 'purpose', 'courtroom', 'court_name', 'judge_name'])->all());
            $record->updated_by = $context->user->id;
            $record->save();
        } else {
            $this->schedule->update($record, collect($data)->except(['outcome', 'adjournment_reason', 'assigned_to'])->all(), $context->user);
        }
        $this->assign($context, $record, $assignee);

        return ApiResponse::success(['hearing' => $this->detail($record->refresh(), $request)], __('hearings.updated'));
    }

    /** POST /api/v1/hearings/{hearing}/outcome — held, adjourned (optionally to a next date) or cancelled. */
    public function outcome(HearingOutcomeRequest $request, string $hearing): JsonResponse
    {
        $context = $this->practice->context($request->user());
        $this->practice->authorize($context, ChamberPermission::ManageHearings);
        $record = $this->access->find($context, $hearing);
        $this->writableCase($context, $record->legalCase->uuid);
        if (! $record->isScheduled()) {
            ApiAbort::with(__('hearings.not_scheduled'), 'hearing_not_scheduled', 409);
        }

        $data = $request->validated();
        $next = $data['next_hearing'] ?? null;
        if ($next !== null && $next['hearing_date'] <= $record->hearing_date->toDateString()) {
            throw ValidationException::withMessages(['next_hearing.hearing_date' => [__('hearings.validation.next_after')]]);
        }

        $this->schedule->recordOutcome(
            $record,
            HearingStatus::from($data['status']),
            $data['outcome'] ?? null,
            $data['adjournment_reason'] ?? null,
            $next,
            $context->user,
        );
        // The next hearing stays with the member who attended this one.
        $nextHearing = $record->refresh()->next;
        if ($nextHearing !== null && $nextHearing->assigned_to === null && $record->assigned_to !== null) {
            $nextHearing->forceFill(['assigned_to' => $record->assigned_to])->save();
            $this->assignments->hearingAssigned($context, $nextHearing->setRelation('legalCase', $record->legalCase), null);
        }

        return ApiResponse::success(['hearing' => $this->detail($record->refresh(), $request)], __('hearings.outcome_saved'));
    }

    /** GET /api/v1/hearings/{hearing}/reminders — planned and sent reminders with their deliveries. */
    public function reminders(Request $request, string $hearing): JsonResponse
    {
        $context = $this->practice->context($request->user());
        $record = $this->access->find($context, $hearing);

        $items = $record->reminders()
            ->with(['user', 'deliveries'])
            ->orderBy('remind_at')
            ->orderBy('id')
            ->get();

        return ApiResponse::success(['items' => ReminderResource::collection($items)->resolve($request)]);
    }

    /** @return array{0: string, 1: string} */
    private function range(Request $request): array
    {
        $errors = [];
        $parse = function (string $field) use ($request, &$errors): ?Carbon {
            $value = (string) $request->query($field, '');
            $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? Carbon::createFromFormat('!Y-m-d', $value) : false;
            if (! $date || $date->format('Y-m-d') !== $value) {
                $errors[$field] = [__('hearings.validation.range')];

                return null;
            }

            return $date;
        };
        $from = $parse('from');
        $to = $parse('to');
        if ($from && $to && ($to->lessThan($from) || $from->diffInDays($to) > (int) config('legalworkspace.tasks.calendar_max_days', 62))) {
            $errors['to'] = [__('hearings.validation.range')];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$from->toDateString(), $to->toDateString()];
    }

    /**
     * The member named in `assigned_to` (false = field absent). Assigning
     * someone other than yourself needs work.assign.
     *
     * @param  array<string, mixed>  $data
     */
    private function assignee(PracticeContext $context, array $data): User|false|null
    {
        if (! array_key_exists('assigned_to', $data)) {
            return false;
        }
        if ($data['assigned_to'] === null) {
            return null;
        }
        $user = $this->assignments->member($context, (string) $data['assigned_to'], 'assigned_to');
        if ($user->id !== $context->user->id) {
            $this->practice->authorize($context, ChamberPermission::AssignWork);
        }

        return $user;
    }

    private function assign(PracticeContext $context, Hearing $hearing, User|false|null $assignee): void
    {
        if ($assignee === false) {
            return;
        }
        $previous = $hearing->assigned_to;
        $hearing->forceFill(['assigned_to' => $assignee?->id])->save();
        $this->assignments->hearingAssigned($context, $hearing, $previous);
    }

    private function writableCase(PracticeContext $context, string $uuid): LegalCase
    {
        $case = $this->practice->findCase($context, $uuid);
        if ($case->isArchived()) {
            ApiAbort::with(__('practice.case_archived'), 'case_archived', 409);
        }

        return $case;
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Hearing $hearing, Request $request): array
    {
        $hearing->loadMissing(['legalCase', 'previous', 'next', 'assignee']);

        return HearingResource::make($hearing)->resolve($request);
    }
}
