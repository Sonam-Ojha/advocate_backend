<?php

namespace App\Http\Controllers\Api\V1\Documents;

use App\Enums\ChamberPermission;
use App\Http\Controllers\Controller;
use App\Http\Resources\Documents\DocumentFolderResource;
use App\Models\DocumentFolder;
use App\Models\LegalCase;
use App\Services\Practice\PracticeAccess;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Case-wise document folders (one level). Names are unique per case
 * (ignoring case); a folder can only be deleted when it holds no documents.
 */
class DocumentFolderController extends Controller
{
    public function __construct(private readonly PracticeAccess $practice) {}

    /** GET /api/v1/cases/{case}/document-folders (document counts include archived documents) */
    public function index(Request $request, string $case): JsonResponse
    {
        $record = $this->practice->findCase($this->practice->context($request->user()), $case);
        $folders = $record->documentFolders()->withCount(['documents' => fn ($q) => $q->whereNull('archived_at')])->get();

        return ApiResponse::success(DocumentFolderResource::collection($folders)->resolve($request));
    }

    /** POST /api/v1/cases/{case}/document-folders {name} */
    public function store(Request $request, string $case): JsonResponse
    {
        $context = $this->practice->contextWith($request->user(), ChamberPermission::UploadDocuments);
        $record = $this->writable($this->practice->findCase($context, $case));
        $name = $this->name($request, $record);

        $folder = new DocumentFolder(['name' => $name]);
        $folder->organization_id = $record->organization_id;
        $folder->case_id = $record->id;
        $folder->created_by = $context->user->id;
        $folder->save();

        return ApiResponse::success(DocumentFolderResource::make($folder)->resolve($request), __('documents.folder_created'), 201);
    }

    /** PATCH /api/v1/cases/{case}/document-folders/{folder} {name} */
    public function update(Request $request, string $case, string $folder): JsonResponse
    {
        $record = $this->writable($this->practice->findCase($this->practice->contextWith($request->user(), ChamberPermission::UploadDocuments), $case));
        $model = $record->documentFolders()->where('uuid', $folder)->firstOrFail();
        $model->update(['name' => $this->name($request, $record, $model)]);

        return ApiResponse::success(DocumentFolderResource::make($model->loadCount('documents'))->resolve($request), __('documents.folder_renamed'));
    }

    /** DELETE /api/v1/cases/{case}/document-folders/{folder} (only when empty) */
    public function destroy(Request $request, string $case, string $folder): JsonResponse
    {
        $record = $this->writable($this->practice->findCase($this->practice->contextWith($request->user(), ChamberPermission::UploadDocuments), $case));
        $model = $record->documentFolders()->where('uuid', $folder)->firstOrFail();
        if ($model->documents()->exists()) {
            ApiAbort::with(__('documents.folder_not_empty'), 'folder_not_empty', 409);
        }
        $model->delete();

        return ApiResponse::success(null, __('documents.folder_deleted'));
    }

    private function name(Request $request, LegalCase $case, ?DocumentFolder $current = null): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $request->validate([
            'name' => ['required', 'string', 'max:80'],
        ])['name']));

        $taken = $case->documentFolders()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($current, fn ($q) => $q->where('id', '!=', $current->id))
            ->exists();
        if ($name === '' || $taken) {
            throw ValidationException::withMessages(['name' => [__('documents.folder_name_taken')]]);
        }

        return $name;
    }

    private function writable(LegalCase $case): LegalCase
    {
        if ($case->isArchived()) {
            ApiAbort::with(__('practice.case_archived'), 'case_archived', 409);
        }

        return $case;
    }
}
