<?php

namespace App\Http\Controllers\Api\V1\Admin\Security;

use App\Http\Controllers\Controller;
use App\Services\Security\SecurityConsole;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sessions in the console (Phase 19, D3): the admin sessions overview (who is in the console, two-factor, device, last
 * activity; end one with re-auth and a reason) and the sessions of one advocate or client (`security.view` / `security.edit`).
 */
class SecuritySessionController extends Controller
{
    public function __construct(private readonly SecurityConsole $console) {}

    /** GET /api/v1/admin/security/sessions */
    public function admins(Request $request): JsonResponse
    {
        return ApiResponse::success(['items' => $this->console->adminSessions($request->user())]);
    }

    /** POST /api/v1/admin/security/sessions/{session}/end {reason} (re-auth) */
    public function endAdmin(Request $request, string $session): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $this->console->endAdminSession($session, $request->user(), $data['reason']);

        return ApiResponse::success(null, __('security.messages.session_ended'));
    }

    /** GET /api/v1/admin/people/{user}/sessions — app sign-ins and website sessions of an advocate or client. */
    public function person(string $user): JsonResponse
    {
        $person = $this->console->findPerson($user);

        return ApiResponse::success(['user' => $this->console->person($person), 'items' => $this->console->personSessions($person)]);
    }

    /** POST /api/v1/admin/people/{user}/sessions/{session}/end {reason} — {session}: an app sign-in id or a website session uuid. */
    public function endPerson(Request $request, string $user, string $session): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $this->console->endPersonSession($this->console->findPerson($user), $session, $request->user(), $data['reason']);

        return ApiResponse::success(null, __('security.messages.session_ended'));
    }
}
