<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\LegalCategory;
use App\Http\Controllers\Api\V1\Ai\LegalLibraryController;
use App\Http\Controllers\Api\V1\Ai\LegalLibraryPayloads;
use App\Http\Controllers\Controller;
use App\Models\LegalImportRun;
use App\Models\LegalSource;
use App\Services\Ai\Legal\Import\ActCatalogue;
use App\Services\Ai\Legal\Import\HighCourtOpenData;
use App\Services\Ai\Legal\Import\LegalImportException;
use App\Services\Ai\Legal\Import\LegalImports;
use App\Services\Ai\Legal\LegalLibraryIndex;
use App\Services\Ai\Legal\LegalLibraryWorkflow;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * Super Admin management of the legal reference library: bulk import from a
 * JSON file, the official act catalogue (links only), judgments from the free
 * open datasets, update checks, the search index, and the history of import
 * runs. Nothing is pre-loaded; every figure reported here is of entries that
 * were really written.
 */
class LegalLibraryAdminController extends Controller
{
    public function __construct(
        private readonly LegalImports $imports,
        private readonly LegalLibraryIndex $index,
        private readonly ActCatalogue $catalogue,
        private readonly LegalLibraryWorkflow $workflow,
    ) {}

    /** GET /api/v1/admin/ai/library?search=&kind=&text_status=&status=&origin=&publication=&category=&page= (every publication status) */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'publication' => ['nullable', Rule::in(LegalSource::PUBLICATIONS)],
            'category' => ['nullable', Rule::in([...LegalCategory::values(), 'none'])],
        ]);

        return ApiResponse::success(LegalLibraryController::list($request, admin: true));
    }

    /** GET /api/v1/admin/ai/library/overview */
    public function overview(): JsonResponse
    {
        $count = fn (array $where) => LegalSource::query()->where($where)->count();
        $catalogue = $this->catalogue->read();
        $courts = LegalSource::query()->where('kind', LegalSource::KIND_JUDGMENT)->whereNotNull('court')
            ->selectRaw('court, COUNT(*) as total')->groupBy('court')->orderByDesc('total')->limit(30)->get();

        return ApiResponse::success([
            'acts' => [
                'with_text' => $count(['kind' => LegalSource::KIND_ACT, 'text_status' => LegalSource::TEXT_IMPORTED]),
                'link_only' => $count(['kind' => LegalSource::KIND_ACT, 'text_status' => LegalSource::TEXT_LINK_ONLY]),
                'repealed' => $count(['kind' => LegalSource::KIND_ACT, 'status' => LegalSource::STATUS_REPEALED]),
            ],
            'judgments' => [
                'total' => $count(['kind' => LegalSource::KIND_JUDGMENT]),
                'by_court' => $courts->map(fn ($row) => ['court' => $row->court, 'total' => (int) $row->total])->all(),
            ],
            'index' => $this->index->stats(),
            'catalogue' => [
                'acts' => count($catalogue['acts']),
                'in_library' => $count(['origin' => LegalSource::ORIGIN_CATALOGUE]),
                'verified_on' => $catalogue['verified_on'],
            ],
            'active_run' => ($run = $this->activeRun()) !== null ? LegalLibraryPayloads::run($run) : null,
            // Phase 16: entries per publication status (only published ones are used by the assistant).
            'publication' => array_merge(array_fill_keys(LegalSource::PUBLICATIONS, 0), LegalSource::query()
                ->selectRaw('publication_status, COUNT(*) AS total')->groupBy('publication_status')->toBase()
                ->pluck('total', 'publication_status')->map(fn ($n) => (int) $n)->all()),
        ]);
    }

    /** GET /api/v1/admin/ai/library/{uuid} */
    public function show(string $source): JsonResponse
    {
        return ApiResponse::success(LegalLibraryPayloads::detail(LegalSource::query()->where('uuid', $source)->firstOrFail()));
    }

    /** POST /api/v1/admin/ai/library — multipart `file` (.json ≤ 20 MB) or a JSON body. */
    public function store(Request $request): JsonResponse
    {
        if ($request->hasFile('file') || $request->has('file')) {
            $request->validate(['file' => ['required', 'file', 'max:20480', 'extensions:json']]);
            /** @var UploadedFile $file */
            $file = $request->file('file');
            $payload = json_decode((string) file_get_contents($file->getRealPath()), true);
            if (! is_array($payload)) {
                ApiAbort::with(__('ai.library_invalid_file'), 'validation_failed', 422);
            }
        } else {
            $payload = $request->json()->all();
        }

        // Phase 16 (D8): new entries are drafts unless the admin holds `legal.approve` (`publish=false` keeps drafts
        // anyway); changing a published entry's content needs `legal.approve` too.
        $user = $request->user();
        $publish = $request->has('publish') ? $request->boolean('publish') : null;
        unset($payload['publish']);
        $publication = $this->workflow->publicationFor($user, $publish);
        if (! $this->workflow->canApprove($user)) {
            $this->workflow->ensureMayUpdate($user, $this->workflow->classify($payload));
        }
        $outcome = $this->imports->importPayload($payload, $user, LegalImportRun::TYPE_FILE, $publication);
        if ($publication === LegalSource::PUBLICATION_DRAFT && $outcome['result']['created'] > 0) {
            $this->workflow->tellApprovers($user, $outcome['result']['created'], $outcome['run']);
        }

        return $this->imported($outcome);
    }

    /** POST /api/v1/admin/ai/library/catalogue — adds the official act catalogue (links and facts, no text). */
    public function catalogue(Request $request): JsonResponse
    {
        return $this->imported($this->imports->importCatalogue($request->user()), __('ai.library_catalogue_added'));
    }

    /** GET /api/v1/admin/ai/library/import-options */
    public function importOptions(): JsonResponse
    {
        $courts = [];
        foreach (HighCourtOpenData::COURTS as $code => $name) {
            $courts[] = ['code' => $code, 'name' => $name];
        }

        return ApiResponse::success([
            'sources' => array_keys(LegalImports::SOURCES),
            'high_courts' => $courts,
            'years' => ['min' => 1950, 'max' => now()->year],
            'max_per_run' => (int) config('legalworkspace.ai.library.open_data.max_per_run', 100),
            'license' => HighCourtOpenData::LICENSE,
        ]);
    }

    /** GET /api/v1/admin/ai/library/import-options/benches?year=&court= */
    public function benches(Request $request, HighCourtOpenData $highCourts): JsonResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'between:1950,'.now()->year],
            'court' => ['required', 'string', Rule::in(array_keys(HighCourtOpenData::COURTS))],
        ]);
        try {
            $benches = $highCourts->benches((int) $data['year'], $data['court']);
        } catch (LegalImportException) {
            ApiAbort::with(__('ai.library_source_unreachable'), 'library_source_unreachable', 502);
        }

        return ApiResponse::success(['benches' => $benches]);
    }

    /** GET /api/v1/admin/ai/library/imports?page= */
    public function runs(Request $request): JsonResponse
    {
        $page = LegalImportRun::query()->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (LegalImportRun $run) => LegalLibraryPayloads::run($run)));
    }

    /** GET /api/v1/admin/ai/library/imports/{uuid} */
    public function run(string $run): JsonResponse
    {
        return ApiResponse::success(LegalLibraryPayloads::run(LegalImportRun::query()->where('uuid', $run)->firstOrFail()));
    }

    /** POST /api/v1/admin/ai/library/imports — queue a judgment import from an open dataset. */
    public function startImport(Request $request): JsonResponse
    {
        $type = $request->validate(['type' => ['required', Rule::in(array_keys(LegalImports::SOURCES))]])['type'];
        $this->refuseWhenBusy();

        return $this->started($this->imports->startJudgments($type, $request->except('type'), $request->user()), __('ai.library_import_started'));
    }

    /** POST /api/v1/admin/ai/library/check-updates */
    public function checkUpdates(Request $request): JsonResponse
    {
        $this->refuseWhenBusy();

        return $this->started($this->imports->startUpdateCheck($request->user()), __('ai.library_update_check_started'));
    }

    /** POST /api/v1/admin/ai/library/reindex */
    public function reindex(Request $request): JsonResponse
    {
        $this->refuseWhenBusy();

        return $this->started($this->imports->startReindex($request->user()), __('ai.library_reindex_started'));
    }

    /** DELETE /api/v1/admin/ai/library/{uuid} */
    public function destroy(string $source): JsonResponse
    {
        LegalSource::query()->where('uuid', $source)->firstOrFail()->delete();

        return ApiResponse::success(null, __('ai.library_deleted'));
    }

    /** @param  array{run: LegalImportRun, result: array<string, mixed>}  $outcome */
    private function imported(array $outcome, ?string $message = null): JsonResponse
    {
        $result = $outcome['result'];

        return ApiResponse::success([
            'imported' => array_map(fn (LegalSource $s) => LegalLibraryPayloads::summary($s), $result['imported']),
            'replaced' => $result['replaced'],
            'created' => $result['created'],
            'updated' => $result['updated'],
            'unchanged' => $result['unchanged'],
            'run' => LegalLibraryPayloads::run($outcome['run']),
        ], $message ?? __('ai.library_imported'), 201);
    }

    private function started(LegalImportRun $run, string $message): JsonResponse
    {
        return ApiResponse::success(LegalLibraryPayloads::run($run->refresh()), $message, 202);
    }

    private function activeRun(): ?LegalImportRun
    {
        return LegalImportRun::query()->whereIn('status', [LegalImportRun::STATUS_QUEUED, LegalImportRun::STATUS_RUNNING])
            ->where('created_at', '>=', now()->subHours(2))->orderByDesc('id')->first();
    }

    /** One run at a time: two imports writing the same entries would only fight each other. */
    private function refuseWhenBusy(): void
    {
        if ($this->activeRun() !== null) {
            ApiAbort::with(__('ai.library_import_busy'), 'library_import_busy', 409);
        }
    }
}
