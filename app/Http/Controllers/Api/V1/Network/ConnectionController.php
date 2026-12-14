<?php

namespace App\Http\Controllers\Api\V1\Network;

use App\Http\Controllers\Controller;
use App\Models\AdvocateConnection;
use App\Services\Network\Connections;
use App\Services\Network\NetworkPayloads;
use App\Services\Network\NetworkProfiles;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Connection requests and connected advocates (Phase 13). */
class ConnectionController extends Controller
{
    public function __construct(
        private readonly Connections $connections,
        private readonly NetworkProfiles $profiles,
        private readonly NetworkPayloads $payloads,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['box' => ['nullable', Rule::in(['connections', 'received', 'sent'])]]);
        $user = $request->user();
        $query = match ($data['box'] ?? 'connections') {
            'received' => $this->connections->received($user)->orderByDesc('requested_at'),
            'sent' => $this->connections->sent($user)->orderByDesc('requested_at'),
            default => $this->connections->accepted($user)->orderByDesc('responded_at'),
        };
        $page = $query->with(['requester.networkProfile.items', 'requester.advocateProfile', 'addressee.networkProfile.items', 'addressee.advocateProfile'])
            ->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (AdvocateConnection $row) => $this->payloads->connection($row, $user)),
            'counts' => $this->connections->counts($user),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'advocate' => ['required', 'uuid'],
            'message' => ['nullable', 'string', 'max:300'],
        ]);
        $user = $request->user();
        $to = $this->profiles->advocates()->where('users.uuid', $data['advocate'])->firstOrFail();
        [$row, $created] = $this->connections->request($user, $to, $data['message'] ?? null);

        return ApiResponse::success($this->payloads->connection($row->load(['requester', 'addressee']), $user), __('network.request_sent'), $created ? 201 : 200);
    }

    public function accept(Request $request, string $connection): JsonResponse
    {
        $row = $this->connections->accept($request->user(), $connection);

        return ApiResponse::success($this->payloads->connection($row->load(['requester', 'addressee']), $request->user()), __('network.request_accepted'));
    }

    public function reject(Request $request, string $connection): JsonResponse
    {
        $this->connections->reject($request->user(), $connection);

        return ApiResponse::success(null, __('network.request_rejected'));
    }

    public function destroy(Request $request, string $connection): JsonResponse
    {
        $this->connections->end($request->user(), $connection);

        return ApiResponse::success(null, __('network.connection_ended'));
    }
}
