<?php

namespace App\Http\Controllers\Api\V1\Account;

use App\Enums\OnboardingAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Account\OnboardingRequest;
use App\Http\Requests\Account\UpdatePreferencesRequest;
use App\Services\Preferences\Preferences;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 15 (docs/PHASE_15_PLAN.md §3): the signed-in user's theme, text size and onboarding checklist, the same on the
 * website and in the app. The dashboard is not customizable (owner rule 2026-12-16): its widgets and quick actions are the
 * fixed defaults of the role, with availability decided by the server.
 */
class PreferencesController extends Controller
{
    public function __construct(private readonly Preferences $preferences) {}

    /** GET /api/v1/account/preferences */
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->preferences->payload($request->user()));
    }

    /** PATCH /api/v1/account/preferences */
    public function update(UpdatePreferencesRequest $request): JsonResponse
    {
        $this->preferences->update($request->user(), $request->validated());

        return ApiResponse::success($this->preferences->payload($request->user()), __('preferences.saved'));
    }


    /** PATCH /api/v1/account/onboarding {action, tip?} */
    public function onboarding(OnboardingRequest $request): JsonResponse
    {
        $data = $request->validated();
        $this->preferences->onboarding($request->user(), OnboardingAction::from($data['action']), $data['tip'] ?? null);

        return ApiResponse::success($this->preferences->payload($request->user()));
    }
}
