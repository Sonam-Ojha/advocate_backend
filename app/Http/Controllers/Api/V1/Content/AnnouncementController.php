<?php

namespace App\Http\Controllers\Api\V1\Content;

use App\Http\Controllers\Controller;
use App\Services\Announcements\AnnouncementPayloads;
use App\Services\Announcements\Announcements;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Announcements for advocates and clients (Phase 16, group C; web and app): the live ones meant for me, and my receipts.
 * Anything not live or not meant for the reader is a 404.
 */
class AnnouncementController extends Controller
{
    public function __construct(
        private readonly Announcements $announcements,
        private readonly AnnouncementPayloads $payloads,
    ) {}

    /** GET /api/v1/announcements */
    public function index(Request $request): JsonResponse
    {
        $rows = $this->announcements->activeFor($request->user());

        return ApiResponse::success([
            'items' => $rows->map(fn (array $row) => $this->payloads->forUser($row['announcement'], $row['receipt']))->all(),
        ]);
    }

    /** POST /api/v1/announcements/{announcement}/seen */
    public function seen(Request $request, string $announcement): JsonResponse
    {
        $item = $this->announcements->findFor($request->user(), $announcement);
        $receipt = $this->announcements->mark($item, $request->user(), 'seen_at');

        return ApiResponse::success($this->payloads->forUser($item, $receipt));
    }

    /** POST /api/v1/announcements/{announcement}/acknowledge — only for announcements that ask for it. */
    public function acknowledge(Request $request, string $announcement): JsonResponse
    {
        $item = $this->announcements->findFor($request->user(), $announcement);
        if (! $item->requires_acknowledgement) {
            return ApiResponse::error(__('announcements.errors.no_acknowledgement'), 'announcement_no_acknowledgement', 409);
        }
        $receipt = $this->announcements->mark($item, $request->user(), 'acknowledged_at');

        return ApiResponse::success($this->payloads->forUser($item, $receipt), __('announcements.messages.acknowledged'));
    }

    /** POST /api/v1/announcements/{announcement}/dismiss — dismissible ones; one that needs acknowledgement is acknowledged first. */
    public function dismiss(Request $request, string $announcement): JsonResponse
    {
        $user = $request->user();
        $item = $this->announcements->findFor($user, $announcement);
        if (! $item->dismissible) {
            return ApiResponse::error(__('announcements.errors.not_dismissible'), 'announcement_not_dismissible', 409);
        }
        if ($item->requires_acknowledgement) {
            $receipt = $this->announcements->mark($item, $user, 'seen_at');
            if ($receipt->acknowledged_at === null) {
                return ApiResponse::error(__('announcements.errors.acknowledge_first'), 'announcement_acknowledge_first', 409);
            }
        }
        $this->announcements->mark($item, $user, 'dismissed_at');

        return ApiResponse::success(null, __('announcements.messages.dismissed'));
    }
}
