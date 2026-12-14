<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminDashboard;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Super Admin dashboard (Phase 16): real platform counts for a date range; sections follow the admin's permissions. */
class AdminDashboardController extends Controller
{
    public function __construct(private readonly AdminDashboard $dashboard) {}

    /** GET /api/v1/admin/dashboard?from=Y-m-d&to=Y-m-d (default: the last 30 days; at most 366 days). */
    public function show(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return ApiResponse::success([
            ...$this->dashboard->build($request->user(), $data['from'] ?? null, $data['to'] ?? null),
            'currency' => (string) config('legalworkspace.subscriptions.currency', 'INR'),
        ]);
    }
}
