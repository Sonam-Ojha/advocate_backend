<?php

namespace App\Http\Controllers\Api\V1\Chambers;

use App\Enums\ChamberPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chambers\CaseAssignmentRequest;
use App\Http\Requests\Chambers\ClientAssignmentRequest;
use App\Http\Resources\Practice\CaseResource;
use App\Http\Resources\Practice\ClientResource;
use App\Services\Chambers\ChamberAssignments;
use App\Services\Practice\PracticeAccess;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

/** Assigning cases and clients to members of the current practice (Phase 08, work.assign). */
class AssignmentController extends Controller
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly ChamberAssignments $assignments,
    ) {}

    /** PUT /api/v1/cases/{case}/assignment */
    public function case(CaseAssignmentRequest $request, string $case): JsonResponse
    {
        $context = $this->practice->context($request->user());
        $this->practice->authorize($context, ChamberPermission::AssignWork);
        $record = $this->practice->findCase($context, $case);
        $data = $request->validated();
        $record = $this->assignments->assignCase($context, $record, $data['advocate_id'], $data['team'] ?? null);
        $record->load(['clients', 'acts', 'advocate', 'team']);

        return ApiResponse::success(['case' => CaseResource::make($record)->resolve($request)], __('chambers.assignment_saved'));
    }

    /** PUT /api/v1/clients/{client}/assignment */
    public function client(ClientAssignmentRequest $request, string $client): JsonResponse
    {
        $context = $this->practice->context($request->user());
        $this->practice->authorize($context, ChamberPermission::AssignWork);
        $record = $this->practice->findClient($context, $client);
        $record = $this->assignments->assignClient($context, $record, $request->validated('advocate_id'));
        $record->load(['latestInvitation', 'advocate']);

        return ApiResponse::success(['client' => ClientResource::make($record)->resolve($request)], __('chambers.assignment_saved'));
    }
}
