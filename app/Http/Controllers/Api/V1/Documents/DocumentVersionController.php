<?php

namespace App\Http\Controllers\Api\V1\Documents;

use App\Enums\ChamberPermission;
use App\Enums\DocumentActivityType;
use App\Enums\DocumentSource;
use App\Http\Controllers\Controller;
use App\Http\Resources\Documents\DocumentVersionResource;
use App\Models\Document;
use App\Rules\DocumentFile;
use App\Services\Documents\DocumentAccess;
use App\Services\Documents\DocumentActivityLogger;
use App\Services\Documents\DocumentFiles;
use App\Services\Practice\PracticeAccess;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Version history: every new file becomes the next version and the current
 * one; restoring copies an earlier version into a new current version, so
 * history is never rewritten.
 */
class DocumentVersionController extends Controller
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly DocumentAccess $access,
        private readonly DocumentFiles $files,
        private readonly DocumentActivityLogger $activity,
    ) {}

    /** GET /api/v1/documents/{document}/versions */
    public function index(Request $request, string $document): JsonResponse
    {
        $model = $this->access->find($this->practice->context($request->user()), $document);

        return ApiResponse::success(DocumentVersionResource::collection($model->versions()->with('uploader')->get())->resolve($request));
    }

    /** POST /api/v1/documents/{document}/versions (multipart: file) */
    public function store(Request $request, string $document): JsonResponse
    {
        $context = $this->practice->contextWith($request->user(), ChamberPermission::UploadDocuments);
        $model = $this->writable($this->access->find($context, $document));
        $request->validate(['file' => ['required', new DocumentFile]], [], ['file' => __('documents.attributes.file')]);
        $file = $request->file('file');

        $version = $this->files->addVersion($model, $file, $file->getClientOriginalName(), DocumentSource::Upload, $context->user);
        $model->touch();
        $this->activity->log($model, DocumentActivityType::VersionAdded, $context->user, [
            'version' => $version->version_number,
            'file' => $version->original_name,
        ]);

        return ApiResponse::success(DocumentVersionResource::make($version->load('uploader'))->resolve($request), __('documents.version_added'), 201);
    }

    /** POST /api/v1/documents/{document}/versions/{version}/restore */
    public function restore(Request $request, string $document, string $version): JsonResponse
    {
        $context = $this->practice->contextWith($request->user(), ChamberPermission::UploadDocuments);
        $model = $this->writable($this->access->find($context, $document));
        $old = $model->versions()->where('uuid', $version)->firstOrFail();

        if ($old->id === $model->current_version_id) {
            ApiAbort::with(__('documents.version_already_current'), 'version_current', 409);
        }

        $new = $this->files->restoreVersion($model, $old, $context->user);
        $model->touch();
        $this->activity->log($model, DocumentActivityType::VersionRestored, $context->user, [
            'from' => $old->version_number,
            'version' => $new->version_number,
        ]);

        return ApiResponse::success(DocumentVersionResource::make($new->load('uploader'))->resolve($request), __('documents.version_restored'), 201);
    }

    private function writable(Document $document): Document
    {
        if ($document->isArchived()) {
            ApiAbort::with(__('documents.archived'), 'document_archived', 409);
        }
        if ($document->legalCase->isArchived()) {
            ApiAbort::with(__('practice.case_archived'), 'case_archived', 409);
        }

        return $document;
    }
}
