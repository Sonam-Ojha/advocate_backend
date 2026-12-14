<?php

namespace App\Http\Controllers\Api\V1\Admin\Security;

use App\Enums\SecurityAlertRule;
use App\Enums\SecurityAlertSeverity;
use App\Enums\SecurityAlertStatus;
use App\Http\Controllers\Controller;
use App\Models\SecurityAlert;
use App\Services\Security\SecurityConsole;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Suspicious sign-in alerts in the console (Phase 19, D4): `security.view` to read, `security.edit` to acknowledge or resolve. */
class SecurityAlertController extends Controller
{
    public function __construct(private readonly SecurityConsole $console) {}

    /** GET /api/v1/admin/security/alerts?status=&severity=&rule=&page= */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(SecurityAlertStatus::class)],
            'severity' => ['nullable', Rule::enum(SecurityAlertSeverity::class)],
            'rule' => ['nullable', Rule::enum(SecurityAlertRule::class)],
        ]);
        $page = $this->console->alerts($filters)->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (SecurityAlert $a) => $this->console->alertPayload($a)),
            'counts' => $this->console->alertCounts(),
        ]);
    }

    /** GET /api/v1/admin/security/alerts/{alert} */
    public function show(string $alert): JsonResponse
    {
        return ApiResponse::success($this->console->alertPayload($this->console->findAlert($alert)));
    }

    /** POST /api/v1/admin/security/alerts/{alert}/acknowledge {note?} */
    public function acknowledge(Request $request, string $alert): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);
        $row = $this->console->acknowledge($this->console->findAlert($alert), $request->user(), $data['note'] ?? null);

        return ApiResponse::success($this->console->alertPayload($row), __('security.messages.alert_acknowledged'));
    }

    /** POST /api/v1/admin/security/alerts/{alert}/resolve {note} */
    public function resolve(Request $request, string $alert): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:3', 'max:1000']]);
        $row = $this->console->resolve($this->console->findAlert($alert), $request->user(), $data['note']);

        return ApiResponse::success($this->console->alertPayload($row), __('security.messages.alert_resolved'));
    }
}
