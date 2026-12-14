<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\CourtDataSource;
use App\Enums\CourtType;
use App\Http\Controllers\Controller;
use App\Models\AdminImportPreview;
use App\Models\Court;
use App\Services\Ai\Legal\LegalLibraryWorkflow;
use App\Services\Courts\CourtMaster;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Phase 16 court master data (web only, `admin:courts.*`): courts with district / complex / establishment code / address /
 * pincode / source, hierarchy listings, activation, deletion of unused courts and CSV import with a preview. Admins type
 * or upload the data; no court website or court API is ever called.
 */
class CourtMasterController extends Controller
{
    public function __construct(
        private readonly CourtMaster $master,
        private readonly LegalLibraryWorkflow $previews,
    ) {}

    /** GET admin/courts/master?q=&type=&state=&district=&complex=&active=&source=&page= */
    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $page = $this->master->query($filters)->withCount('courtrooms')
            ->orderBy('courts.state')->orderBy('courts.district')->orderBy('courts.name')->orderBy('courts.id')
            ->paginate(Paginated::perPage($request))->withQueryString();
        $all = $this->master->query([...$filters, 'active' => null]);

        return ApiResponse::success([
            ...Paginated::make($page, fn (Court $c) => $this->court($c)),
            'counts' => [
                'total' => (clone $all)->count(),
                'active' => (clone $all)->where('courts.is_active', true)->count(),
                'inactive' => (clone $all)->where('courts.is_active', false)->count(),
            ],
        ]);
    }

    /** GET admin/courts/master/hierarchy?state=&district= — states, or a state's districts, or a district's complexes. */
    public function hierarchy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'state' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
        ]);
        $state = $data['state'] ?? null;

        return ApiResponse::success($this->master->hierarchy($state, $state !== null ? ($data['district'] ?? null) : null));
    }

    /** GET admin/courts/master/{court} */
    public function show(string $court): JsonResponse
    {
        $model = $this->find($court)->loadCount('courtrooms');
        $usage = $this->master->usage($model);

        return ApiResponse::success($this->court($model) + ['usage' => $usage, 'can_delete' => array_sum($usage) === 0]);
    }

    /** POST admin/courts/master */
    public function store(Request $request): JsonResponse
    {
        $court = $this->master->create($request->user(), $request->validate(CourtMaster::rules(false)));

        return ApiResponse::success($this->court($court->loadCount('courtrooms')), __('courts.court_added'), 201);
    }

    /** PATCH admin/courts/master/{court} */
    public function update(Request $request, string $court): JsonResponse
    {
        $model = $this->find($court);
        $data = $request->validate(CourtMaster::rules(true));

        return ApiResponse::success($this->court($this->master->update($model, $data)->loadCount('courtrooms')), __('courts.court_saved'));
    }

    /** POST admin/courts/master/{court}/status {active, reason?} */
    public function status(Request $request, string $court): JsonResponse
    {
        $data = $request->validate([
            'active' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'min:3', 'max:1000'],
        ]);
        $model = $this->master->setActive($this->find($court), (bool) $data['active'], $data['reason'] ?? null);

        return ApiResponse::success($this->court($model->loadCount('courtrooms')), __('courts.court_saved'));
    }

    /** DELETE admin/courts/master/{court} {reason?} — only a court nothing refers to (422 court_in_use otherwise). */
    public function destroy(Request $request, string $court): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'min:3', 'max:1000']]);
        $this->master->delete($this->find($court), $data['reason'] ?? null);

        return ApiResponse::success(null, __('admin_courts.deleted'));
    }

    /** POST admin/courts/master/import-previews — multipart `file` (.csv). */
    public function preview(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:'.max(1, (int) config('legalworkspace.community_admin.courts_csv_max_kb', 1024)),
            'extensions:csv,txt', 'mimetypes:text/plain,text/csv,application/csv,application/vnd.ms-excel']]);
        $preview = $this->master->preview($request->user(), $request->file('file'));

        return ApiResponse::success($this->previewPayload($preview), __('admin_courts.preview_ready'), 201);
    }

    /** GET admin/courts/master/import-previews/{preview} */
    public function showPreview(Request $request, string $preview): JsonResponse
    {
        return ApiResponse::success($this->previewPayload($this->ownPreview($request, $preview)));
    }

    /** POST admin/courts/master/import-previews/{preview}/commit */
    public function commit(Request $request, string $preview): JsonResponse
    {
        $model = $this->ownPreview($request, $preview);
        $this->previews->ensureOpen($model, AdminImportPreview::KIND_COURTS);
        $result = $this->master->commit($request->user(), $model);

        return ApiResponse::success(['preview' => $model->uuid, ...$result], __('admin_courts.imported', $result), 201);
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::enum(CourtType::class)],
            'state' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
            'complex' => ['nullable', 'string', 'max:200'],
            'active' => ['nullable', 'boolean'],
            'source' => ['nullable', Rule::in([CourtDataSource::Manual->value, CourtDataSource::Community->value, 'none'])],
        ]);
        $data['q'] = trim((string) ($data['q'] ?? ''));
        $data['active'] = array_key_exists('active', $data) && $data['active'] !== null ? (bool) $data['active'] : null;

        return $data;
    }

    private function find(string $uuid): Court
    {
        return Court::query()->where('uuid', $uuid)->firstOrFail();
    }

    private function ownPreview(Request $request, string $uuid): AdminImportPreview
    {
        return AdminImportPreview::query()->where('uuid', $uuid)->where('kind', AdminImportPreview::KIND_COURTS)
            ->where('admin_user_id', $request->user()->id)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function court(Court $c): array
    {
        return [
            'uuid' => $c->uuid,
            'name' => $c->name,
            'type' => $c->type instanceof CourtType ? $c->type->value : $c->type,
            'state' => $c->state,
            'district' => $c->district,
            'city' => $c->city,
            'complex_name' => $c->complex_name,
            'establishment_code' => $c->establishment_code,
            'address' => $c->address,
            'pincode' => $c->pincode,
            'source' => $c->source,
            'is_active' => (bool) $c->is_active,
            'courtrooms_count' => (int) ($c->courtrooms_count ?? 0),
            'updated_at' => $c->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function previewPayload(AdminImportPreview $p): array
    {
        return [
            'uuid' => $p->uuid,
            'columns' => CourtMaster::CSV_COLUMNS,
            'counts' => $p->summary['counts'] ?? [],
            'rows' => $p->summary['rows'] ?? [],
            'expires_at' => $p->expires_at->toIso8601String(),
            'expired' => $p->expired(),
            'committed_at' => $p->committed_at?->toIso8601String(),
            'result' => $p->result,
        ];
    }
}
