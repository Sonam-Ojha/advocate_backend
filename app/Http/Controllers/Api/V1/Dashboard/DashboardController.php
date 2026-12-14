<?php

namespace App\Http\Controllers\Api\V1\Dashboard;

use App\Http\Controllers\Controller;
use App\Services\Dashboard\AdvocateDashboard;
use App\Services\Dashboard\ClientDashboard;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Role dashboards. Access is enforced by the portal permission on each route.
 */
class DashboardController extends Controller
{
    /** GET /api/v1/dashboard/advocate */
    public function advocate(Request $request, AdvocateDashboard $dashboard): JsonResponse
    {
        return ApiResponse::success($dashboard->build($request->user(), $request));
    }

    /** GET /api/v1/dashboard/client */
    public function client(Request $request, ClientDashboard $dashboard): JsonResponse
    {
        return ApiResponse::success($dashboard->build($request->user(), $request));
    }
}
