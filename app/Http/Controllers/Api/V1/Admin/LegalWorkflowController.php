<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\LegalCategory;
use App\Http\Controllers\Api\V1\Ai\LegalLibraryPayloads;
use App\Http\Controllers\Controller;
use App\Models\AdminImportPreview;
use App\Models\LegalSource;
use App\Services\Ai\Legal\LegalLibraryWorkflow;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * Phase 16 legal library workflow (web only, `admin:legal.*`): publish / archive (`legal.approve`), Hindi title and
 * summary and category (`legal.edit`), categories with counts, and the bulk import preview + commit (`legal.create`).
 * The library itself (list, import, runs) stays in LegalLibraryAdminController.
 */
class LegalWorkflowController extends Controller
{
    public function __construct(private readonly LegalLibraryWorkflow $workflow) {}

    /** GET admin/ai/library/categories */
    public function categories(): JsonResponse
    {
        $counts = LegalSource::query()->selectRaw('category, COUNT(*) AS total')->groupBy('category')->toBase()->pluck('total', 'category');

        return ApiResponse::success([
            'items' => array_map(fn (LegalCategory $c) => [
                'key' => $c->value, 'label' => __('admin_legal.categories.'.$c->value), 'entries' => (int) ($counts[$c->value] ?? 0),
            ], LegalCategory::cases()),
            'uncategorised' => (int) ($counts[''] ?? 0),
        ]);
    }

    /** PATCH admin/ai/library/{source}/details {title_hi?, summary_hi?, category?} */
    public function details(Request $request, string $source): JsonResponse
    {
        $data = $request->validate([
            'title_hi' => ['sometimes', 'nullable', 'string', 'max:250'],
            'summary_hi' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'category' => ['sometimes', 'nullable', Rule::enum(LegalCategory::class)],
        ]);
        $model = $this->workflow->updateDetails($this->find($source), $data);

        return ApiResponse::success(LegalLibraryPayloads::detail($model), __('admin_legal.saved'));
    }

    /** POST admin/ai/library/{source}/publish */
    public function publish(Request $request, string $source): JsonResponse
    {
        $model = $this->workflow->publish($request->user(), $this->find($source));

        return ApiResponse::success(LegalLibraryPayloads::summary($model), __('admin_legal.published'));
    }

    /** POST admin/ai/library/{source}/archive {reason} */
    public function archive(Request $request, string $source): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $model = $this->workflow->archive($request->user(), $this->find($source), $data['reason']);

        return ApiResponse::success(LegalLibraryPayloads::summary($model), __('admin_legal.archived'));
    }

    /** POST admin/ai/library/import-previews — multipart `file` (.json ≤ 20 MB) or a JSON body, in the admin import format. */
    public function preview(Request $request): JsonResponse
    {
        if ($request->hasFile('file') || $request->has('file')) {
            $request->validate(['file' => ['required', 'file', 'max:20480', 'extensions:json', 'mimetypes:application/json,text/plain']]);
            /** @var UploadedFile $file */
            $file = $request->file('file');
            $payload = json_decode((string) file_get_contents($file->getRealPath()), true);
            if (! is_array($payload)) {
                ApiAbort::with(__('ai.library_invalid_file'), 'validation_failed', 422);
            }
        } else {
            $payload = $request->json()->all();
        }
        $preview = $this->workflow->preview($request->user(), $payload);

        return ApiResponse::success($this->payload($preview), __('admin_legal.preview_ready'), 201);
    }

    /** GET admin/ai/library/import-previews/{preview} — only the admin who made it. */
    public function showPreview(Request $request, string $preview): JsonResponse
    {
        return ApiResponse::success($this->payload($this->ownPreview($request, $preview)));
    }

    /** POST admin/ai/library/import-previews/{preview}/commit {publish?} */
    public function commit(Request $request, string $preview): JsonResponse
    {
        $data = $request->validate(['publish' => ['sometimes', 'boolean']]);
        $model = $this->ownPreview($request, $preview);
        $outcome = $this->workflow->commit($request->user(), $model, isset($data['publish']) ? (bool) $data['publish'] : null);
        $result = $outcome['result'];

        return ApiResponse::success([
            'preview' => $model->uuid,
            'publication' => $outcome['publication'],
            'created' => $result['created'],
            'updated' => $result['updated'],
            'unchanged' => $result['unchanged'],
            'imported' => array_map(fn (LegalSource $s) => LegalLibraryPayloads::summary($s), $result['imported']),
            'run' => LegalLibraryPayloads::run($outcome['run']),
        ], __('ai.library_imported'), 201);
    }

    private function find(string $uuid): LegalSource
    {
        return LegalSource::query()->where('uuid', $uuid)->firstOrFail();
    }

    private function ownPreview(Request $request, string $uuid): AdminImportPreview
    {
        return AdminImportPreview::query()->where('uuid', $uuid)->where('kind', AdminImportPreview::KIND_LEGAL_LIBRARY)
            ->where('admin_user_id', $request->user()->id)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function payload(AdminImportPreview $p): array
    {
        return [
            'uuid' => $p->uuid,
            'counts' => $p->summary['counts'] ?? [],
            'rows' => $p->summary['rows'] ?? [],
            'expires_at' => $p->expires_at->toIso8601String(),
            'expired' => $p->expired(),
            'committed_at' => $p->committed_at?->toIso8601String(),
            'result' => $p->result,
        ];
    }
}
