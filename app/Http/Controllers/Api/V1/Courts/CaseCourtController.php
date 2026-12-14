<?php

namespace App\Http\Controllers\Api\V1\Courts;

use App\Enums\ChamberPermission;
use App\Enums\CourtEntryKind;
use App\Enums\HearingStatus;
use App\Http\Controllers\Controller;
use App\Models\CauseListItem;
use App\Models\CourtCaseEntry;
use App\Models\Document;
use App\Models\LegalCase;
use App\Services\Courts\CauseList;
use App\Services\Courts\CourtPayloads;
use App\Services\Courts\CourtProviders;
use App\Services\Courts\CourtSettings;
use App\Services\Courts\CourtTracking;
use App\Services\Documents\DocumentAccess;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The court record of a case (Phase 12): status, hearing history and orders,
 * typed by the advocate or brought from a court data provider by CNR number.
 * Scope follows the case (PracticeAccess; out of scope = 404); writes need
 * the "hearings.manage" chamber permission.
 */
class CaseCourtController extends Controller
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly CourtTracking $tracking,
        private readonly CourtProviders $providers,
        private readonly CourtSettings $settings,
        private readonly CauseList $causeList,
        private readonly DocumentAccess $documents,
        private readonly CourtPayloads $payloads,
    ) {}

    /** GET /api/v1/cases/{case}/court */
    public function show(Request $request, string $case): JsonResponse
    {
        $context = $this->practice->context($request->user());

        return ApiResponse::success($this->payload($context, $this->practice->findCase($context, $case)));
    }

    /** PUT /api/v1/cases/{case}/court — what the advocate read from the court (source "manual"). */
    public function update(Request $request, string $case): JsonResponse
    {
        [$context, $record] = $this->writable($request, $case);
        $date = ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1950-01-01', 'before_or_equal:2100-12-31'];
        $data = $this->trimmed($request, ['court_status', 'stage', 'filing_number', 'registration_number', 'court_and_judge', 'disposal_nature'])->validate([
            'court_status' => ['sometimes', 'nullable', 'string', 'max:150'],
            'stage' => ['sometimes', 'nullable', 'string', 'max:200'],
            'filing_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'registration_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'court_and_judge' => ['sometimes', 'nullable', 'string', 'max:250'],
            'first_hearing_date' => $date,
            'next_hearing_date' => $date,
            'decision_date' => $date,
            'disposal_nature' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        $this->tracking->saveManual($record, $data, $request->user());

        return ApiResponse::success($this->payload($context, $record), __('courts.record_saved'));
    }

    /** POST /api/v1/cases/{case}/court/refresh — from the court data provider in use, by CNR number. */
    public function refresh(Request $request, string $case): JsonResponse
    {
        [$context, $record] = $this->writable($request, $case);
        $this->tracking->refresh($record, $request->user());

        return ApiResponse::success($this->payload($context, $record), __('courts.record_refreshed'));
    }

    /** POST /api/v1/cases/{case}/court/entries — a hearing that took place, or an order. */
    public function storeEntry(Request $request, string $case): JsonResponse
    {
        [$context, $record] = $this->writable($request, $case);
        $data = $this->entryData($request, partial: false);
        $kind = CourtEntryKind::from($data['kind']);

        $this->tracking->addEntry($record, $kind, $data, $this->document($context, $record, $data), $request->user());

        return ApiResponse::success($this->payload($context, $record), __('courts.entry_saved'), 201);
    }

    /** PATCH /api/v1/cases/{case}/court/entries/{entry} — only entries typed by hand. */
    public function updateEntry(Request $request, string $case, string $entry): JsonResponse
    {
        [$context, $record] = $this->writable($request, $case);
        $row = $this->tracking->findEntry($record, $entry);
        $data = $this->entryData($request, partial: true);

        $this->tracking->updateEntry($row, $data, $this->document($context, $record, $data), array_key_exists('document', $data));

        return ApiResponse::success($this->payload($context, $record), __('courts.entry_saved'));
    }

    /** DELETE /api/v1/cases/{case}/court/entries/{entry} */
    public function destroyEntry(Request $request, string $case, string $entry): JsonResponse
    {
        [$context, $record] = $this->writable($request, $case);
        $this->tracking->deleteEntry($this->tracking->findEntry($record, $entry));

        return ApiResponse::success($this->payload($context, $record), __('courts.entry_deleted'));
    }

    /** @return array{0: PracticeContext, 1: LegalCase} */
    private function writable(Request $request, string $case): array
    {
        $context = $this->practice->context($request->user());
        $record = $this->practice->findCase($context, $case);
        $this->practice->authorize($context, ChamberPermission::ManageHearings);
        if ($record->isArchived()) {
            throw ValidationException::withMessages(['case' => __('courts.case_archived')]);
        }

        return [$context, $record];
    }

    /** @return array<string, mixed> */
    private function entryData(Request $request, bool $partial): array
    {
        $sometimes = $partial ? ['sometimes'] : [];

        return $this->trimmed($request, ['title', 'details', 'judge', 'order_url'])->validate([
            'kind' => $partial ? ['prohibited'] : ['required', Rule::enum(CourtEntryKind::class)],
            'entry_date' => [...$sometimes, 'required', 'date_format:Y-m-d', 'after_or_equal:1950-01-01', 'before_or_equal:2100-12-31'],
            'title' => ['sometimes', 'nullable', 'string', 'max:300'],
            'details' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'next_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1950-01-01', 'before_or_equal:2100-12-31'],
            'judge' => ['sometimes', 'nullable', 'string', 'max:150'],
            // Links to an order are https only (an official court site).
            'order_url' => ['sometimes', 'nullable', 'url:https', 'max:500'],
            // The order as a document of this case (uuid).
            'document' => ['sometimes', 'nullable', 'uuid'],
        ]);
    }

    /** @param  array<string, mixed>  $data */
    private function document(PracticeContext $context, LegalCase $case, array $data): ?Document
    {
        if (empty($data['document'])) {
            return null;
        }
        $document = $this->documents->documents($context)->where('documents.uuid', $data['document'])->where('documents.case_id', $case->id)->first();
        if ($document === null) {
            throw ValidationException::withMessages(['document' => __('courts.document_not_in_case')]);
        }

        return $document;
    }

    private function trimmed(Request $request, array $fields): Request
    {
        $merge = [];
        foreach ($fields as $field) {
            if ($request->has($field) && is_string($request->input($field))) {
                $value = trim($request->input($field));
                $merge[$field] = $value === '' ? null : $value;
            }
        }
        $request->merge($merge);

        return $request;
    }

    /** @return array<string, mixed> */
    private function payload(PracticeContext $context, LegalCase $case): array
    {
        $tracking = $this->tracking->tracking($case);
        $entries = $case->courtEntries()->with(['document', 'author'])->orderByDesc('entry_date')->orderByDesc('id')->limit(500)->get();
        $documentIds = $entries->pluck('document_id')->filter()->unique()->values()->all();
        $visible = $documentIds === [] ? [] : $this->documents->documents($context)->whereIn('documents.id', $documentIds)->pluck('documents.id')->all();
        $today = $this->settings->todayString();

        $courtNext = $tracking?->next_hearing_date?->toDateString();
        $inDiary = $courtNext !== null && $case->hearings()
            ->where('status', HearingStatus::Scheduled->value)->whereDate('hearing_date', $courtNext)->exists();

        $provider = $this->providers->active();
        $list = fn (CourtEntryKind $kind): array => $entries->filter(fn (CourtCaseEntry $e) => $e->kind === $kind)
            ->map(fn (CourtCaseEntry $e) => $this->payloads->entry($e, $visible))->values()->all();

        return [
            'case' => [
                ...$this->payloads->caseRef($case),
                'cnr_number' => $case->cnr_number,
                'court_name' => $case->court_name,
                'archived' => $case->isArchived(),
                'next_hearing_date' => $case->next_hearing_date?->toDateString(),
            ],
            'tracking' => $this->payloads->tracking($tracking),
            // The court's next date is not in the diary yet: the client offers to schedule that hearing.
            'next_date_in_diary' => $courtNext === null ? null : $inDiary,
            'hearings' => $list(CourtEntryKind::Hearing),
            'orders' => $list(CourtEntryKind::Order),
            'cause_list' => $case->causeListItems()->with(['courtroom.court', 'author'])
                ->whereDate('list_date', '>=', $today)->orderBy('list_date')->orderBy('item_number')->limit(50)->get()
                ->map(fn (CauseListItem $item) => $this->payloads->causeItem($item->setRelation('legalCase', $case)))->all(),
            'provider' => $provider ? [
                'key' => $provider->key->value,
                'label' => $provider->key->label(),
                'source' => $provider->key->source()->value,
            ] : null,
            'can_refresh' => $provider !== null && $case->cnr_number !== null && $case->cnr_number !== '',
            'can_manage' => $context->can(ChamberPermission::ManageHearings) && ! $case->isArchived(),
        ];
    }
}
