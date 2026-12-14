<?php

namespace App\Http\Controllers\Api\V1\Ai;

use App\Enums\LegalCategory;
use App\Http\Controllers\Controller;
use App\Models\LegalSource;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Read-only legal reference library for advocates (Phase 10): lets the apps
 * open the act section or judgment a verified citation points at.
 */
class LegalLibraryController extends Controller
{
    /** GET /api/v1/ai/library?search=&kind=&text_status=&status=&origin=&page= */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'kind' => ['nullable', Rule::in(LegalSource::KINDS)],
            'text_status' => ['nullable', Rule::in(LegalSource::TEXT_STATUSES)],
            'status' => ['nullable', Rule::in(LegalSource::STATUSES)],
            'origin' => ['nullable', Rule::in(LegalSource::ORIGINS)],
        ]);

        return ApiResponse::success(self::list($request));
    }

    /** GET /api/v1/ai/library/{uuid}?section= */
    public function show(Request $request, string $source): JsonResponse
    {
        $model = LegalSource::query()->published()->where('uuid', $source)->firstOrFail();

        return ApiResponse::success(LegalLibraryPayloads::detail($model, (string) $request->query('section', ''), LegalLibraryPayloads::READER_BODY_CHARACTERS));
    }

    /**
     * Advocates see published entries only; the Super Admin list (`$admin`) sees every publication status and can filter by
     * `publication` (draft | published | archived) and `category` (a LegalCategory value, or `none`).
     *
     * @return array<string, mixed>
     */
    public static function list(Request $request, bool $admin = false): array
    {
        $search = trim((string) $request->query('search', ''));
        $kind = $request->query('kind');
        $publication = $request->query('publication');
        $category = $request->query('category');
        $page = LegalSource::query()
            ->withCount('sections')
            ->when(! $admin, fn (Builder $q) => $q->published())
            ->when($admin && in_array($publication, LegalSource::PUBLICATIONS, true), fn (Builder $q) => $q->where('publication_status', $publication))
            ->when($admin && $category === 'none', fn (Builder $q) => $q->whereNull('category'))
            ->when($admin && is_string($category) && LegalCategory::tryFrom($category) !== null, fn (Builder $q) => $q->where('category', $category))
            ->when(in_array($kind, LegalSource::KINDS, true), fn (Builder $q) => $q->where('kind', $kind))
            ->when(in_array($request->query('text_status'), LegalSource::TEXT_STATUSES, true), fn (Builder $q) => $q->where('text_status', $request->query('text_status')))
            ->when(in_array($request->query('status'), LegalSource::STATUSES, true), fn (Builder $q) => $q->where('status', $request->query('status')))
            ->when(in_array($request->query('origin'), LegalSource::ORIGINS, true), fn (Builder $q) => $q->where('origin', $request->query('origin')))
            ->when($search !== '', function (Builder $q) use ($search) {
                $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
                $q->where(fn (Builder $w) => $w->whereRaw('LOWER(title) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(short_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(citations) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(case_number) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(court) LIKE ?', [$like]));
            })
            ->orderBy('kind')
            ->orderBy('title')
            ->paginate(Paginated::perPage($request));

        return Paginated::make($page, fn (LegalSource $s) => LegalLibraryPayloads::summary($s));
    }
}
