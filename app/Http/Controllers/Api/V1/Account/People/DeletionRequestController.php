<?php

namespace App\Http\Controllers\Api\V1\Account\People;

use App\Http\Controllers\Controller;
use App\Services\People\AccountDeletions;
use App\Services\People\PeoplePayloads;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An advocate's or client's own account deletion (web and app): the account closes at once (deactivated and signed out;
 * no data is erased). Admin accounts cannot use this.
 */
class DeletionRequestController extends Controller
{
    public function __construct(
        private readonly AccountDeletions $deletions,
        private readonly PeoplePayloads $payloads,
    ) {}

    /** POST /api/v1/account/deletion-request {reason?, confirm: true} — closes the account now. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
            'confirm' => ['required', 'accepted'],
        ]);
        $row = $this->deletions->request($request->user(), $data['reason'] ?? null);

        return ApiResponse::success(['request' => $this->payloads->deletionRequest($row)], __('admin_people.messages.deletion_requested'), 201);
    }
}
