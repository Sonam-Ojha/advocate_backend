<?php

namespace App\Http\Controllers\Api\V1\ClientPortal;

use App\Enums\CaseStatus;
use App\Enums\NoteVisibility;
use App\Http\Controllers\Controller;
use App\Http\Resources\Documents\ClientDocumentResource;
use App\Http\Resources\Practice\CaseActivityResource;
use App\Http\Resources\Practice\CaseNoteResource;
use App\Http\Resources\Practice\ClientCaseResource;
use App\Models\LegalCase;
use App\Services\Documents\DocumentAccess;
use App\Services\Practice\ClientPortalAccess;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Client portal: the signed-in client's own cases (through accepted
 * invitations), with client-visible notes and timeline entries only.
 */
class MyCaseController extends Controller
{
    public function __construct(
        private readonly ClientPortalAccess $access,
        private readonly DocumentAccess $documents,
    ) {}

    /** GET /api/v1/my/cases?q&status&page&per_page */
    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $status = CaseStatus::tryFrom((string) $request->query('status', ''));

        $page = $this->access->cases($request->user())
            ->with(['advocate', 'organization'])
            ->when($q !== '', fn (Builder $query) => Like::any($query, ['cases.title', 'cases.case_number', 'cases.cnr_number', 'cases.court_name'], $q))
            ->when($status, fn (Builder $query) => $query->where('cases.status', $status->value))
            ->orderByRaw('CASE WHEN cases.next_hearing_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('cases.next_hearing_date')
            ->orderByDesc('cases.updated_at')
            ->orderByDesc('cases.id')
            ->paginate(Paginated::perPage($request))
            ->withQueryString();

        return ApiResponse::success(Paginated::make($page, fn (LegalCase $case) => ClientCaseResource::make($case)->resolve($request)));
    }

    /** GET /api/v1/my/cases/{case} */
    public function show(Request $request, string $case): JsonResponse
    {
        $record = $this->access->findCase($request->user(), $case);
        $record->load(['advocate', 'organization', 'acts']);

        $notes = $record->notes()
            ->with('author')
            ->where('visibility', NoteVisibility::Client->value)
            ->latest()->orderByDesc('id')->limit(100)->get();
        $timeline = $record->activities()
            ->with('actor')
            ->where('client_visible', true)
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit(100)->get();

        $documents = $this->documents->forClient($request->user())
            ->where('documents.case_id', $record->id)
            ->with(['legalCase', 'currentVersion', 'uploader', 'activeShares.client'])
            ->orderByDesc('documents.updated_at')->orderByDesc('documents.id')->limit(100)->get();

        return ApiResponse::success([
            'case' => ClientCaseResource::make($record)->resolve($request),
            'documents' => ClientDocumentResource::collection($documents)->resolve($request),
            'notes' => CaseNoteResource::collection($notes)->resolve($request),
            'timeline' => collect(CaseActivityResource::collection($timeline)->resolve($request))
                ->map(fn (array $entry) => collect($entry)->except('client_visible')->all())
                ->values()->all(),
        ]);
    }
}
