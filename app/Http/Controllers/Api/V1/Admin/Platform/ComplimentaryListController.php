<?php

namespace App\Http\Controllers\Api\V1\Admin\Platform;

use App\Enums\ComplimentaryType;
use App\Http\Controllers\Controller;
use App\Models\ComplimentaryAccess;
use App\Models\User;
use App\Services\Billing\ComplimentaryDirectory;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Platform-wide complimentary access list and figures (Phase 16, docs/COMPLIMENTARY_ACCESS.md). Grant, change, revoke and
 * reactivate are the Phase 11 endpoints under admin/billing/subscribers/{user}/complimentary (complimentary.* permissions).
 */
class ComplimentaryListController extends Controller
{
    public function __construct(private readonly ComplimentaryDirectory $directory) {}

    /** GET /api/v1/admin/complimentary?search=&status=&type=&expiring_within=&granted_by=&page= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(ComplimentaryDirectory::STATUSES)],
            'type' => ['nullable', Rule::enum(ComplimentaryType::class)],
            'expiring_within' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'granted_by' => ['nullable', 'uuid'],
        ]);
        $grantedBy = null;
        if (isset($data['granted_by'])) {
            $grantedBy = User::query()->where('uuid', $data['granted_by'])->value('id') ?? 0;
        }

        $page = $this->directory->query([...$data, 'granted_by' => $grantedBy])
            ->orderByRaw('CASE WHEN revoked_at IS NULL THEN 0 ELSE 1 END')
            ->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expires_at')->orderByDesc('id')
            ->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (ComplimentaryAccess $access) => $this->directory->present($access)));
    }

    /** GET /api/v1/admin/complimentary/stats */
    public function stats(): JsonResponse
    {
        return ApiResponse::success($this->directory->stats());
    }
}
