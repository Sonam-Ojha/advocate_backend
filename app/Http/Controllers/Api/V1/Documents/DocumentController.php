<?php

namespace App\Http\Controllers\Api\V1\Documents;

use App\Enums\CaseActivityType;
use App\Enums\ChamberPermission;
use App\Enums\DocumentAccessLevel;
use App\Enums\DocumentActivityType;
use App\Enums\DocumentCategory;
use App\Enums\DocumentSource;
use App\Enums\OcrStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Documents\DocumentScanRequest;
use App\Http\Requests\Documents\DocumentUpdateRequest;
use App\Http\Requests\Documents\DocumentUploadRequest;
use App\Http\Resources\Documents\DocumentResource;
use App\Http\Resources\Documents\DocumentVersionResource;
use App\Jobs\ExtractDocumentText;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentFolder;
use App\Models\DocumentVersion;
use App\Models\LegalCase;
use App\Services\Documents\DocumentAccess;
use App\Services\Documents\DocumentActivityLogger;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\DocumentScanner;
use App\Services\Documents\DocumentSharing;
use App\Services\Documents\DocumentTags;
use App\Services\Practice\CaseActivityLogger;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Case documents for advocates (Phase 06). Every lookup goes through
 * DocumentAccess (case scope + access level); out-of-scope uuids are 404.
 * Archived documents and documents of archived cases are read-only.
 */
class DocumentController extends Controller
{
    private const RELATIONS = ['legalCase', 'folder', 'tags', 'currentVersion.uploader', 'uploader', 'activeShares.client'];

    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly DocumentAccess $access,
        private readonly DocumentFiles $files,
        private readonly DocumentTags $tags,
        private readonly DocumentSharing $sharing,
        private readonly DocumentActivityLogger $activity,
        private readonly CaseActivityLogger $caseActivity,
    ) {}

    /**
     * GET /api/v1/documents
     * q (title, description, file name, tags, extracted text), case (uuid), folder (uuid | none),
     * category, tag, type=pdf|image|word|spreadsheet|text, text=<ocr status>, shared=yes|no,
     * access=case_team|restricted, state=active|archived|all, sort=recent|title|created, page, per_page.
     */
    public function index(Request $request): JsonResponse
    {
        $context = $this->practice->context($request->user());
        $q = trim((string) $request->query('q', ''));
        $state = (string) $request->query('state', 'active');
        $category = DocumentCategory::tryFrom((string) $request->query('category', ''));
        $access = DocumentAccessLevel::tryFrom((string) $request->query('access', ''));
        $textStatus = OcrStatus::tryFrom((string) $request->query('text', ''));
        $case = (string) $request->query('case', '');
        $folder = (string) $request->query('folder', '');
        $tag = trim((string) $request->query('tag', ''));
        $type = (string) $request->query('type', '');
        $shared = (string) $request->query('shared', '');

        $query = $this->access->documents($context)
            ->with(self::RELATIONS)
            ->withCount('versions')
            ->when($case !== '', fn (Builder $b) => $b->whereHas('legalCase', fn (Builder $c) => $c->where('cases.uuid', $case)))
            ->when($folder === 'none', fn (Builder $b) => $b->whereNull('documents.folder_id'))
            ->when($folder !== '' && $folder !== 'none', fn (Builder $b) => $b->whereHas('folder', fn (Builder $f) => $f->where('uuid', $folder)))
            ->when($state === 'active', fn (Builder $b) => $b->whereNull('documents.archived_at'))
            ->when($state === 'archived', fn (Builder $b) => $b->whereNotNull('documents.archived_at'))
            ->when($category, fn (Builder $b) => $b->where('documents.category', $category->value))
            ->when($access, fn (Builder $b) => $b->where('documents.access_level', $access->value))
            ->when($tag !== '', fn (Builder $b) => $b->whereHas('tags', fn (Builder $t) => $t->whereRaw('LOWER(name) = ?', [mb_strtolower($tag)])))
            ->when($shared === 'yes', fn (Builder $b) => $b->whereHas('activeShares'))
            ->when($shared === 'no', fn (Builder $b) => $b->whereDoesntHave('activeShares'))
            ->when($textStatus, fn (Builder $b) => $b->whereHas('currentVersion', fn (Builder $v) => $v->where('ocr_status', $textStatus->value)))
            ->when($type !== '', fn (Builder $b) => $b->whereHas('currentVersion', fn (Builder $v) => match ($type) {
                'pdf' => $v->where('extension', 'pdf'),
                'image' => $v->where('mime_type', 'like', 'image/%'),
                'word' => $v->whereIn('extension', ['doc', 'docx']),
                'spreadsheet' => $v->whereIn('extension', ['xls', 'xlsx']),
                'text' => $v->where('extension', 'txt'),
                default => $v,
            }))
            ->when($q !== '', fn (Builder $b) => $this->search($b, $q));

        match ((string) $request->query('sort', 'recent')) {
            'title' => $query->orderBy('documents.title'),
            'created' => $query->orderByDesc('documents.created_at'),
            default => $query->orderByDesc('documents.updated_at'),
        };
        $query->orderByDesc('documents.id');

        $page = $query->paginate(Paginated::perPage($request))->withQueryString();

        return ApiResponse::success(Paginated::make($page, fn (Document $d) => $this->present($d, $context, $request, $q)));
    }

    /** POST /api/v1/cases/{case}/documents (multipart: files[], category, title?, folder?, tags[]?, access_level?, description?) */
    public function store(DocumentUploadRequest $request, string $case): JsonResponse
    {
        $context = $this->practice->contextWith($request->user(), ChamberPermission::UploadDocuments);
        $record = $this->writableCase($this->practice->findCase($context, $case));
        $data = $request->validated();
        $folder = $this->folderFor($record, $data['folder'] ?? null);
        $files = $request->file('files');

        $created = [];
        foreach ($files as $file) {
            $title = count($files) === 1 && filled($data['title'] ?? null)
                ? $data['title']
                : $this->titleFromName($file->getClientOriginalName());

            $created[] = DB::transaction(function () use ($record, $context, $data, $folder, $file, $title) {
                $document = $this->newDocument($record, $context, $data, $folder, $title);
                $version = $this->files->addVersion($document, $file, $file->getClientOriginalName(), DocumentSource::Upload, $context->user);
                $this->tags->sync($document, $data['tags'] ?? []);
                $this->activity->log($document, DocumentActivityType::Uploaded, $context->user, ['file' => $version->original_name]);

                return $document;
            });
        }

        $this->caseActivity->log($record, CaseActivityType::DocumentAdded, $context->user, [
            'count' => count($created),
            'titles' => array_slice(array_map(fn (Document $d) => $d->title, $created), 0, 5),
        ]);
        $record->touch();

        $items = array_map(fn (Document $d) => $this->present($this->reload($d), $context, $request), $created);

        return ApiResponse::success(['items' => $items], trans_choice('documents.uploaded', count($items), ['count' => count($items)]), 201);
    }

    /** POST /api/v1/cases/{case}/documents/scan (multipart: pages[], crops[i][x|y|width|height], rotations[i], format=pdf|image, title, category, …) */
    public function scan(DocumentScanRequest $request, string $case, DocumentScanner $scanner): JsonResponse
    {
        $context = $this->practice->contextWith($request->user(), ChamberPermission::UploadDocuments);
        $record = $this->writableCase($this->practice->findCase($context, $case));
        $data = $request->validated();
        $folder = $this->folderFor($record, $data['folder'] ?? null);
        $format = $data['format'] ?? 'pdf';

        try {
            $built = $scanner->build($request->file('pages'), $data['crops'] ?? [], $data['rotations'] ?? [], $format);
        } catch (\RuntimeException) {
            ApiAbort::with(__('documents.scan_failed'), 'scan_failed', 422);
        }

        try {
            $document = DB::transaction(function () use ($record, $context, $data, $folder, $built, $format) {
                $document = $this->newDocument($record, $context, $data, $folder, $data['title']);
                $extension = $format === 'image' ? 'jpg' : 'pdf';
                $this->files->addVersion($document, $built['file'], $this->titleFromName($data['title']).'.'.$extension, DocumentSource::Scan, $context->user, [
                    'page_count' => $built['page_count'],
                    'width' => $built['width'],
                    'height' => $built['height'],
                    // A PDF made from images has no text layer: OCR reads the page images instead.
                    'ocr_pages' => $format === 'pdf' ? $built['pages'] : [],
                ]);
                $this->tags->sync($document, $data['tags'] ?? []);
                $this->activity->log($document, DocumentActivityType::Scanned, $context->user, ['pages' => $built['page_count'], 'format' => $format]);

                return $document;
            });
        } finally {
            $scanner->cleanup($built);
        }

        $this->caseActivity->log($record, CaseActivityType::DocumentAdded, $context->user, ['count' => 1, 'titles' => [$document->title]]);
        $record->touch();

        return ApiResponse::success($this->detail($this->reload($document), $context, $request), __('documents.scanned'), 201);
    }

    /** GET /api/v1/documents/{document} */
    public function show(Request $request, string $document): JsonResponse
    {
        $context = $this->practice->context($request->user());

        return ApiResponse::success($this->detail($this->reload($this->access->find($context, $document)), $context, $request));
    }

    /** PATCH /api/v1/documents/{document} */
    public function update(DocumentUpdateRequest $request, string $document): JsonResponse
    {
        $context = $this->practice->contextWith($request->user(), ChamberPermission::UploadDocuments);
        $model = $this->writable($this->access->find($context, $document));
        $model->load(['folder', 'legalCase']);
        $data = $request->validated();
        $before = ['title' => $model->title, 'folder' => $model->folder?->name, 'access' => $model->access_level];

        if (array_key_exists('access_level', $data) && $data['access_level'] !== $model->access_level->value && ! $this->access->canChangeAccess($context, $model)) {
            ApiAbort::with(__('documents.access_change_forbidden'), 'forbidden', 403);
        }

        DB::transaction(function () use ($model, $data, $context, $before) {
            $model->fill(collect($data)->only(['title', 'description', 'category', 'access_level'])->all());
            if (array_key_exists('folder', $data)) {
                $model->folder_id = $this->folderFor($model->legalCase, $data['folder'])?->id;
            }
            $changed = array_keys($model->getDirty());
            $model->save();

            $tagsChanged = false;
            if (array_key_exists('tags', $data)) {
                $old = $model->tags()->pluck('name')->all();
                $new = $this->tags->sync($model, $data['tags']);
                $tagsChanged = $old !== $new;
            }

            $actor = $context->user;
            if (in_array('title', $changed, true)) {
                $this->activity->log($model, DocumentActivityType::Renamed, $actor, ['from' => $before['title'], 'to' => $model->title]);
            }
            if (in_array('folder_id', $changed, true)) {
                $this->activity->log($model, DocumentActivityType::Moved, $actor, ['from' => $before['folder'], 'to' => $model->fresh('folder')?->folder?->name]);
            }
            if (in_array('access_level', $changed, true)) {
                $this->activity->log($model, DocumentActivityType::AccessChanged, $actor, ['from' => $before['access']->value, 'to' => $model->access_level->value]);
                if ($model->access_level === DocumentAccessLevel::Restricted) {
                    $this->sharing->revokeAll($model, $actor);
                }
            }
            $other = array_values(array_intersect($changed, ['description', 'category']));
            if ($tagsChanged) {
                $other[] = 'tags';
            }
            if ($other !== []) {
                $this->activity->log($model, DocumentActivityType::Updated, $actor, ['fields' => $other]);
            }
        });

        return ApiResponse::success($this->detail($this->reload($model), $context, $request), __('documents.updated'));
    }

    /** POST /api/v1/documents/{document}/archive */
    public function archive(Request $request, string $document): JsonResponse
    {
        $context = $this->practice->contextWith($request->user(), ChamberPermission::UploadDocuments);
        $model = $this->access->find($context, $document);
        if (! $model->isArchived()) {
            $model->forceFill(['archived_at' => now()])->save();
            $this->activity->log($model, DocumentActivityType::Archived, $context->user);
        }

        return ApiResponse::success($this->detail($this->reload($model), $context, $request), __('documents.archived_done'));
    }

    /** POST /api/v1/documents/{document}/restore */
    public function restore(Request $request, string $document): JsonResponse
    {
        $context = $this->practice->contextWith($request->user(), ChamberPermission::UploadDocuments);
        $model = $this->access->find($context, $document);
        $this->writableCase($model->legalCase);
        if ($model->isArchived()) {
            $model->forceFill(['archived_at' => null])->save();
            $this->activity->log($model, DocumentActivityType::Restored, $context->user);
        }

        return ApiResponse::success($this->detail($this->reload($model), $context, $request), __('documents.restored'));
    }

    /** GET /api/v1/documents/{document}/download?version=<uuid> */
    public function download(Request $request, string $document): StreamedResponse
    {
        $context = $this->practice->context($request->user());
        $model = $this->access->find($context, $document);
        $version = $this->version($model, $request->query('version'));
        $this->activity->log($model, DocumentActivityType::Downloaded, $context->user, ['version' => $version->version_number]);

        return $this->files->response($version, $this->files->downloadName($model, $version), inline: false);
    }

    /** GET /api/v1/documents/{document}/preview?version=<uuid> (PDF and images only) */
    public function preview(Request $request, string $document): StreamedResponse
    {
        $context = $this->practice->context($request->user());
        $model = $this->access->find($context, $document);
        $version = $this->version($model, $request->query('version'));
        if (! $version->isPreviewable()) {
            ApiAbort::with(__('documents.not_previewable'), 'not_previewable', 415);
        }
        $this->activity->viewed($model, $context->user, $version->uuid);

        return $this->files->response($version, $this->files->downloadName($model, $version), inline: true);
    }

    /** GET /api/v1/documents/{document}/text?version=<uuid>: extracted / recognized text. */
    public function text(Request $request, string $document): JsonResponse
    {
        $context = $this->practice->context($request->user());
        $version = $this->version($this->access->find($context, $document), $request->query('version'));

        return ApiResponse::success([
            'version' => $version->uuid,
            'status' => $version->ocr_status->value,
            'engine' => $version->ocr_engine,
            'languages' => $version->ocr_languages,
            'confidence' => $version->ocr_confidence,
            'error' => $version->ocr_error,
            'text' => $version->ocr_text,
            'completed_at' => $version->ocr_completed_at?->toIso8601String(),
        ]);
    }

    /** POST /api/v1/documents/{document}/text/retry: run text extraction again for the current version. */
    public function retryText(Request $request, string $document): JsonResponse
    {
        $context = $this->practice->contextWith($request->user(), ChamberPermission::UploadDocuments);
        $model = $this->writable($this->access->find($context, $document));
        $version = $this->version($model, null);

        if (! in_array($version->ocr_status, [OcrStatus::Failed, OcrStatus::Unavailable, OcrStatus::NotSupported, OcrStatus::NoText], true)) {
            ApiAbort::with(__('documents.text_not_retryable'), 'text_not_retryable', 409);
        }
        $version->update(['ocr_status' => OcrStatus::Pending, 'ocr_error' => null]);
        $this->activity->log($model, DocumentActivityType::OcrRequested, $context->user, ['version' => $version->version_number]);
        ExtractDocumentText::dispatch($version->id);

        return ApiResponse::success($this->detail($this->reload($model), $context, $request), __('documents.text_requested'));
    }

    /** PUT /api/v1/documents/{document}/shares {clients: [uuid, …]}: exactly these case clients can see it. */
    public function shares(Request $request, string $document): JsonResponse
    {
        $context = $this->practice->contextWith($request->user(), ChamberPermission::ShareDocuments);
        $model = $this->access->find($context, $document);
        $this->writableCase($model->legalCase);
        $data = $request->validate([
            'clients' => ['present', 'array', 'max:50'],
            'clients.*' => ['uuid', 'distinct'],
        ]);

        $result = $this->sharing->set($model, $data['clients'], $context->user);
        $message = match (true) {
            $result['added'] !== [] => __('documents.shared'),
            $result['removed'] !== [] => __('documents.unshared'),
            default => __('documents.updated'),
        };

        return ApiResponse::success($this->detail($this->reload($model), $context, $request), $message);
    }

    // ── helpers ────────────────────────────────────────────────────────────

    /** Title, description, file name, tags or extracted text contain the term. */
    private function search(Builder $query, string $q): void
    {
        $pattern = Like::pattern($q);
        $query->where(fn (Builder $w) => $w
            ->whereRaw("LOWER(documents.title) LIKE ? ESCAPE '!'", [$pattern])
            ->orWhereRaw("LOWER(documents.description) LIKE ? ESCAPE '!'", [$pattern])
            ->orWhereHas('tags', fn (Builder $t) => $t->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern]))
            ->orWhereHas('currentVersion', fn (Builder $v) => $v
                ->whereRaw("LOWER(original_name) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(ocr_text) LIKE ? ESCAPE '!'", [$pattern])));
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Document $document, PracticeContext $context, Request $request, string $q = ''): array
    {
        $data = DocumentResource::make($document)->withAccess($this->access->canChangeAccess($context, $document))->resolve($request);
        $data['match'] = $q !== '' ? $this->snippet((string) $document->currentVersion?->ocr_text, $q) : null;

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Document $document, PracticeContext $context, Request $request): array
    {
        $document->load(['versions.uploader', 'legalCase.clients']);

        return [
            'document' => $this->present($document, $context, $request),
            'versions' => DocumentVersionResource::collection($document->versions)->resolve($request),
            // Who it can be shared with: this case's clients (portal = they can sign in to see it).
            'case_clients' => $document->legalCase->clients
                ->whereNull('archived_at')
                ->map(fn (Client $c) => ['uuid' => $c->uuid, 'name' => $c->name, 'portal' => $c->user_id !== null])
                ->values()->all(),
        ];
    }

    /** A short passage of the extracted text around the search term. */
    private function snippet(string $text, string $q): ?string
    {
        $pos = mb_stripos($text, $q);
        if ($text === '' || $pos === false) {
            return null;
        }
        $start = max(0, $pos - 60);
        $piece = (string) preg_replace('/\s+/u', ' ', mb_substr($text, $start, mb_strlen($q) + 140));

        return ($start > 0 ? '… ' : '').trim($piece).' …';
    }

    private function reload(Document $document): Document
    {
        return $document->fresh(self::RELATIONS)->loadCount('versions');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function newDocument(LegalCase $case, PracticeContext $context, array $data, ?DocumentFolder $folder, string $title): Document
    {
        $document = new Document([
            'title' => mb_substr($title, 0, 200),
            'description' => $data['description'] ?? null,
            'category' => $data['category'],
            'access_level' => $data['access_level'] ?? DocumentAccessLevel::CaseTeam->value,
        ]);
        $document->organization_id = $case->organization_id;
        $document->case_id = $case->id;
        $document->folder_id = $folder?->id;
        $document->uploaded_by = $context->user->id;
        $document->save();

        return $document->setRelation('legalCase', $case);
    }

    private function titleFromName(string $name): string
    {
        $base = pathinfo($name, PATHINFO_FILENAME);
        $base = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', str_replace(['_'], ' ', $base)));

        return $base === '' ? __('documents.untitled') : mb_substr($base, 0, 200);
    }

    private function folderFor(LegalCase $case, ?string $uuid): ?DocumentFolder
    {
        if ($uuid === null || $uuid === '') {
            return null;
        }
        $folder = $case->documentFolders()->where('uuid', $uuid)->first();
        if ($folder === null) {
            ApiAbort::with(__('documents.folder_not_in_case'), 'validation_error', 422);
        }

        return $folder;
    }

    private function version(Document $document, mixed $uuid): DocumentVersion
    {
        $version = is_string($uuid) && $uuid !== ''
            ? $document->versions()->where('uuid', $uuid)->first()
            : $document->currentVersion;

        if ($version === null) {
            abort(404);
        }

        return $version;
    }

    private function writableCase(LegalCase $case): LegalCase
    {
        if ($case->isArchived()) {
            ApiAbort::with(__('practice.case_archived'), 'case_archived', 409);
        }

        return $case;
    }

    private function writable(Document $document): Document
    {
        if ($document->isArchived()) {
            ApiAbort::with(__('documents.archived'), 'document_archived', 409);
        }
        $this->writableCase($document->legalCase);

        return $document;
    }
}
