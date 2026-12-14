<?php

namespace App\Http\Controllers\Api\V1\Practice;

use App\Enums\CaseActivityType;
use App\Enums\ChamberPermission;
use App\Enums\NoteVisibility;
use App\Http\Controllers\Controller;
use App\Http\Requests\Practice\CaseNoteRequest;
use App\Http\Resources\Practice\CaseNoteResource;
use App\Models\CaseNote;
use App\Models\LegalCase;
use App\Services\Practice\CaseActivityLogger;
use App\Services\Practice\PracticeAccess;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Case notes. Private notes stay within the practice; client-visible notes
 * also appear in the client portal. Only a note's author can edit or delete it.
 */
class CaseNoteController extends Controller
{
    public function __construct(
        private readonly PracticeAccess $access,
        private readonly CaseActivityLogger $activity,
    ) {}

    /** GET /api/v1/cases/{case}/notes?visibility=private|client */
    public function index(Request $request, string $case): JsonResponse
    {
        $record = $this->access->findCase($this->access->context($request->user()), $case);
        $visibility = NoteVisibility::tryFrom((string) $request->query('visibility', ''));

        $page = $record->notes()
            ->with('author')
            ->when($visibility, fn ($q) => $q->where('visibility', $visibility->value))
            ->latest()
            ->orderByDesc('id')
            ->paginate(Paginated::perPage($request))
            ->withQueryString();

        return ApiResponse::success(Paginated::make($page, fn (CaseNote $note) => CaseNoteResource::make($note)->resolve($request)));
    }

    /** POST /api/v1/cases/{case}/notes */
    public function store(CaseNoteRequest $request, string $case): JsonResponse
    {
        $context = $this->access->contextWith($request->user(), ChamberPermission::ManageCases);
        $record = $this->writable($this->access->findCase($context, $case));

        $note = new CaseNote($request->validated());
        $note->author_id = $context->user->id;
        $record->notes()->save($note);

        if ($note->visibility === NoteVisibility::Client) {
            $this->activity->log($record, CaseActivityType::NoteShared, $context->user, ['note' => $note->uuid]);
        }
        $record->touch();

        return ApiResponse::success(CaseNoteResource::make($note->load('author'))->resolve($request), __('practice.note_created'), 201);
    }

    /** PATCH /api/v1/cases/{case}/notes/{note} */
    public function update(CaseNoteRequest $request, string $case, string $note): JsonResponse
    {
        $context = $this->access->contextWith($request->user(), ChamberPermission::ManageCases);
        $record = $this->writable($this->access->findCase($context, $case));
        $model = $this->ownNote($record, $note, $context->user->id);

        $wasPrivate = $model->visibility === NoteVisibility::Private;
        $model->fill($request->validated())->save();

        if ($wasPrivate && $model->visibility === NoteVisibility::Client) {
            $this->activity->log($record, CaseActivityType::NoteShared, $context->user, ['note' => $model->uuid]);
        }

        return ApiResponse::success(CaseNoteResource::make($model->load('author'))->resolve($request), __('practice.note_updated'));
    }

    /** DELETE /api/v1/cases/{case}/notes/{note} */
    public function destroy(Request $request, string $case, string $note): JsonResponse
    {
        $context = $this->access->contextWith($request->user(), ChamberPermission::ManageCases);
        $record = $this->writable($this->access->findCase($context, $case));
        $this->ownNote($record, $note, $context->user->id)->delete();

        return ApiResponse::success(null, __('practice.note_deleted'));
    }

    private function writable(LegalCase $case): LegalCase
    {
        if ($case->isArchived()) {
            ApiAbort::with(__('practice.case_archived'), 'case_archived', 409);
        }

        return $case;
    }

    private function ownNote(LegalCase $case, string $uuid, int $userId): CaseNote
    {
        $note = $case->notes()->where('uuid', $uuid)->firstOrFail();
        if ($note->author_id !== $userId) {
            ApiAbort::with(__('practice.note_not_author'), 'forbidden', 403);
        }

        return $note;
    }
}
