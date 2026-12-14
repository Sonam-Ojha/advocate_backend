<?php

namespace App\Http\Controllers\Api\V1\Documents;

use App\Http\Controllers\Controller;
use App\Http\Resources\Documents\DocumentActivityResource;
use App\Models\DocumentTag;
use App\Services\Documents\DocumentAccess;
use App\Services\Practice\PracticeAccess;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Practice tags (for filters and suggestions) and a document's activity log. */
class DocumentMetaController extends Controller
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly DocumentAccess $access,
    ) {}

    /** GET /api/v1/document-tags: tags used on documents this advocate can open. */
    public function tags(Request $request): JsonResponse
    {
        $context = $this->practice->context($request->user());
        $documentIds = $this->access->documents($context)->select('documents.id');

        $tags = DocumentTag::query()
            ->where('organization_id', $context->organization->id)
            ->whereHas('documents', fn ($q) => $q->whereIn('documents.id', $documentIds))
            ->orderBy('name')
            ->limit(200)
            ->pluck('name');

        return ApiResponse::success($tags->values()->all());
    }

    /** GET /api/v1/documents/{document}/activity */
    public function activity(Request $request, string $document): JsonResponse
    {
        $model = $this->access->find($this->practice->context($request->user()), $document);
        $page = $model->activities()->with('actor')
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->paginate(Paginated::perPage($request))->withQueryString();

        return ApiResponse::success(Paginated::make($page, fn ($a) => DocumentActivityResource::make($a)->resolve($request)));
    }
}
