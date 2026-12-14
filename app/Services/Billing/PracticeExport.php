<?php

namespace App\Services\Billing;

use App\Http\Resources\Hearings\HearingResource;
use App\Http\Resources\Practice\CaseResource;
use App\Http\Resources\Practice\ClientResource;
use App\Http\Resources\Tasks\TaskResource;
use App\Models\Document;
use App\Models\LegalCase;
use App\Services\Documents\DocumentAccess;
use App\Services\Hearings\HearingAccess;
use App\Services\Practice\PracticeAccess;
use App\Services\Tasks\TaskAccess;
use Illuminate\Http\Request;

/**
 * The advocate's own data as one JSON document (Phase 11), available in
 * every access state — also in read-only mode. It reads through the same
 * scopes as the screens (PracticeAccess, HearingAccess, TaskAccess,
 * DocumentAccess, the practice selected with X-Practice), so it never
 * contains anything the advocate could not open. Document files are not
 * embedded: each one is downloaded through the normal protected endpoint,
 * which stays available in read-only mode.
 */
class PracticeExport
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly HearingAccess $hearings,
        private readonly TaskAccess $tasks,
        private readonly DocumentAccess $documents,
    ) {}

    /** @return array<string, mixed> */
    public function build(Request $request): array
    {
        $context = $this->practice->context($request->user());
        $max = max(1, (int) config('legalworkspace.subscriptions.export_max_records', 5000));

        $clients = $this->practice->clients($context)->with('advocate')->orderBy('clients.id')->limit($max)->get();
        $cases = $this->practice->cases($context)->with(['advocate', 'clients', 'acts', 'team'])->orderBy('cases.id')->limit($max)->get();
        $hearings = $this->hearings->hearings($context)->with(['legalCase', 'assignee'])->orderBy('hearings.id')->limit($max)->get();
        $tasks = $this->tasks->tasks($context)->with(['legalCase', 'assignee', 'creator'])->orderBy('tasks.id')->limit($max)->get();
        $documents = $this->documents->documents($context)->with(['legalCase', 'currentVersion'])->orderBy('documents.id')->limit($max)->get();

        $notes = [];
        foreach ($cases as $case) {
            /** @var LegalCase $case */
            foreach ($case->notes()->orderBy('id')->get() as $note) {
                $notes[] = [
                    'case' => $case->uuid,
                    'visibility' => $note->visibility?->value,
                    'body' => $note->body,
                    'created_at' => $note->created_at?->toIso8601String(),
                ];
            }
        }

        return [
            'exported_at' => now()->toIso8601String(),
            'practice' => ['uuid' => $context->organization->uuid, 'name' => $context->organization->name],
            'counts' => [
                'clients' => $clients->count(),
                'cases' => $cases->count(),
                'case_notes' => count($notes),
                'hearings' => $hearings->count(),
                'tasks' => $tasks->count(),
                'documents' => $documents->count(),
            ],
            'truncated' => max($clients->count(), $cases->count(), $hearings->count(), $tasks->count(), $documents->count()) >= $max,
            'clients' => $clients->map(fn ($client) => ClientResource::make($client)->resolve($request))->all(),
            'cases' => $cases->map(fn ($case) => CaseResource::make($case)->resolve($request))->all(),
            'case_notes' => $notes,
            'hearings' => $hearings->map(fn ($hearing) => HearingResource::make($hearing)->resolve($request))->all(),
            'tasks' => $tasks->map(fn ($task) => TaskResource::make($task)->resolve($request))->all(),
            'documents' => $documents->map(fn (Document $document) => [
                'uuid' => $document->uuid,
                'title' => $document->title,
                'description' => $document->description,
                'category' => $document->category->value,
                'case' => ['uuid' => $document->legalCase->uuid, 'title' => $document->legalCase->title],
                'file_name' => $document->currentVersion?->original_name,
                'mime_type' => $document->currentVersion?->mime_type,
                'size_bytes' => $document->currentVersion?->size_bytes,
                'archived_at' => $document->archived_at?->toIso8601String(),
                'created_at' => $document->created_at?->toIso8601String(),
            ])->all(),
        ];
    }
}
