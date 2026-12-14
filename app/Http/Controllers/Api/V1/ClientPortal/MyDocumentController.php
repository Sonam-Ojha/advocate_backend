<?php

namespace App\Http\Controllers\Api\V1\ClientPortal;

use App\Enums\DocumentActivityType;
use App\Enums\DocumentCategory;
use App\Http\Controllers\Controller;
use App\Http\Resources\Documents\ClientDocumentResource;
use App\Models\Document;
use App\Services\Documents\DocumentAccess;
use App\Services\Documents\DocumentActivityLogger;
use App\Services\Documents\DocumentFiles;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Client portal: documents an advocate shared with the signed-in client
 * (DocumentAccess::forClient). Only the current file, never earlier
 * versions, extracted text or internal details. Views and downloads are
 * logged in the document's activity log.
 */
class MyDocumentController extends Controller
{
    private const RELATIONS = ['legalCase', 'currentVersion', 'uploader', 'activeShares.client'];

    public function __construct(
        private readonly DocumentAccess $access,
        private readonly DocumentFiles $files,
        private readonly DocumentActivityLogger $activity,
    ) {}

    /** GET /api/v1/my/documents?q&case&category&page&per_page */
    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $case = (string) $request->query('case', '');
        $category = DocumentCategory::tryFrom((string) $request->query('category', ''));

        $page = $this->access->forClient($request->user())
            ->with(self::RELATIONS)
            ->when($q !== '', fn (Builder $b) => Like::any($b, ['documents.title'], $q))
            ->when($case !== '', fn (Builder $b) => $b->whereHas('legalCase', fn (Builder $c) => $c->where('cases.uuid', $case)))
            ->when($category, fn (Builder $b) => $b->where('documents.category', $category->value))
            ->orderByDesc('documents.updated_at')
            ->orderByDesc('documents.id')
            ->paginate(Paginated::perPage($request))
            ->withQueryString();

        return ApiResponse::success(Paginated::make($page, fn (Document $d) => ClientDocumentResource::make($d)->resolve($request)));
    }

    /** GET /api/v1/my/documents/{document} */
    public function show(Request $request, string $document): JsonResponse
    {
        $model = $this->access->findForClient($request->user(), $document)->load(self::RELATIONS);

        return ApiResponse::success(ClientDocumentResource::make($model)->resolve($request));
    }

    /** GET /api/v1/my/documents/{document}/download */
    public function download(Request $request, string $document): StreamedResponse
    {
        $model = $this->access->findForClient($request->user(), $document)->load('currentVersion');
        $version = $model->currentVersion;
        $this->activity->log($model, DocumentActivityType::Downloaded, $request->user(), ['version' => $version->version_number]);

        return $this->files->response($version, $this->files->downloadName($model, $version), inline: false);
    }

    /** GET /api/v1/my/documents/{document}/preview */
    public function preview(Request $request, string $document): StreamedResponse
    {
        $model = $this->access->findForClient($request->user(), $document)->load('currentVersion');
        $version = $model->currentVersion;
        if (! $version->isPreviewable()) {
            ApiAbort::with(__('documents.not_previewable'), 'not_previewable', 415);
        }
        $this->activity->viewed($model, $request->user(), $version->uuid);

        return $this->files->response($version, $this->files->downloadName($model, $version), inline: true);
    }
}
