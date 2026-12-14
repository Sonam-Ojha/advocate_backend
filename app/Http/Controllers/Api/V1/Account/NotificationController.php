<?php

namespace App\Http\Controllers\Api\V1\Account;

use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationResource;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * In-app notifications of the signed-in user (any role).
 */
class NotificationController extends Controller
{
    /** Most recent notifications shown by the list endpoint. */
    public const LIST_LIMIT = 30;

    /** GET /api/v1/account/notifications */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $items = $user->notifications()->limit(self::LIST_LIMIT)->get();

        return ApiResponse::success(
            NotificationResource::collection($items)->resolve($request),
            meta: ['unread_count' => $user->unreadNotifications()->count()],
        );
    }

    /** POST /api/v1/account/notifications/{id}/read */
    public function read(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $notification = $user->notifications()->whereKey($id)->firstOrFail();
        $notification->markAsRead();

        return ApiResponse::success(
            NotificationResource::make($notification)->resolve($request),
            meta: ['unread_count' => $user->unreadNotifications()->count()],
        );
    }

    /** POST /api/v1/account/notifications/read-all */
    public function readAll(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return ApiResponse::success(null, meta: ['unread_count' => 0]);
    }
}
