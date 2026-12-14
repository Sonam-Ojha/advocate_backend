<?php

namespace App\Http\Controllers\Api\V1\Account\People;

use App\Enums\DeletionRequestStatus;
use App\Http\Controllers\Controller;
use App\Models\AccountDeletionRequest;
use App\Services\People\AccountDeletions;
use App\Services\People\PeoplePayloads;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An advocate's or client's own account deletion request (Phase 16; web and app). The platform team reviews it; approval
 * deactivates the account (no data is erased automatically). Admin accounts cannot use this.
 */
class DeletionRequestController extends Controller
{
    public function __construct(
        private readonly AccountDeletions $deletions,
        private readonly PeoplePayloads $payloads,
    ) {}

    /** GET /api/v1/account/deletion-request — the latest request, or null. */
    public function show(Request $request): JsonResponse
    {
        $latest = $this->deletions->latest($request->user());

        return ApiResponse::success(['request' => $latest === null ? null : $this->payloads->deletionRequest($latest)]);
    }

    /** POST /api/v1/account/deletion-request {reason?, confirm: true} */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
            'confirm' => ['required', 'accepted'],
        ]);
        $row = $this->deletions->request($request->user(), $data['reason'] ?? null);

        return ApiResponse::success(['request' => $this->payloads->deletionRequest($row)], __('admin_people.messages.deletion_requested'), 201);
    }

    /** POST /api/v1/account/deletion-request/cancel — while it is pending. */
    public function cancel(Request $request): JsonResponse
    {
        $row = AccountDeletionRequest::query()->where('user_id', $request->user()->id)
            ->where('status', DeletionRequestStatus::Pending->value)->latest('id')->first()
            ?? ApiAbort::with(__('admin_people.errors.no_pending_deletion'), 'no_pending_deletion', 404);
        $this->deletions->cancel($row);

        return ApiResponse::success(['request' => $this->payloads->deletionRequest($row)], __('admin_people.messages.deletion_cancelled'));
    }
}
