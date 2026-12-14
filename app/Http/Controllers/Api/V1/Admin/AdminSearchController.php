<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminSearch;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The console's header search (Phase 16): records the admin may view, with masked contact details. */
class AdminSearchController extends Controller
{
    public function __construct(private readonly AdminSearch $search) {}

    /** GET /api/v1/admin/search?q= (2–100 characters). */
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);

        return ApiResponse::success(['items' => $this->search->search($request->user(), trim($data['q']))]);
    }
}
