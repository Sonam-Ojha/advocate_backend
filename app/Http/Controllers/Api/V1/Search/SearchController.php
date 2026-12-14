<?php

namespace App\Http\Controllers\Api\V1\Search;

use App\Http\Controllers\Controller;
use App\Services\Preferences\CapabilityResolver;
use App\Services\Search\UniversalSearch;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * GET /api/v1/search?q=&type=&page=&per_page= (Phase 15, docs/PHASE_15_PLAN.md §3).
 * Without `type`: `{query, groups: [{type, total, items (≤ 5)}]}` (types with results only);
 * with `type`: `{query, type, items, pagination}`. Scope rules live in the providers.
 */
class SearchController extends Controller
{
    public function __construct(
        private readonly UniversalSearch $search,
        private readonly CapabilityResolver $capabilities,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $can = $this->capabilities->for($request->user());
        $config = config('legalworkspace.search');
        $max = (int) $config['max_per_page'];

        $data = $request->validate([
            'q' => ['required', 'string', 'min:'.(int) $config['min_length'], 'max:'.(int) $config['max_length']],
            'type' => ['nullable', 'string', Rule::in($this->search->types($can))],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.$max],
        ], [
            'q.required' => __('search.errors.query_required'),
            'q.min' => __('search.errors.query_min', ['min' => (int) $config['min_length']]),
            'q.max' => __('search.errors.query_max', ['max' => (int) $config['max_length']]),
            'type.in' => __('search.errors.type'),
            'per_page.min' => __('search.errors.per_page', ['max' => $max]),
            'per_page.max' => __('search.errors.per_page', ['max' => $max]),
        ]);
        $term = trim($data['q']);

        if (empty($data['type'])) {
            return ApiResponse::success($this->search->overview($can, $term));
        }

        return ApiResponse::success($this->search->page(
            $can, $term, $data['type'], (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? $config['per_page']),
        ));
    }
}
