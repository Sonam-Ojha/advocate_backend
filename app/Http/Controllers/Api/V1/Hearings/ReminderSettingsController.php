<?php

namespace App\Http\Controllers\Api\V1\Hearings;

use App\Enums\ChamberPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Hearings\ReminderSettingsRequest;
use App\Jobs\PlanOrganizationReminders;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use App\Services\Reminders\ReminderSettings;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The practice's hearing reminder timings. Every member can read them;
 * owners and admins change them. A change re-plans upcoming reminders on the queue.
 */
class ReminderSettingsController extends Controller
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly ReminderSettings $settings,
    ) {}

    /** GET /api/v1/reminder-settings */
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->payload($this->practice->context($request->user())));
    }

    /** PUT /api/v1/reminder-settings */
    public function update(ReminderSettingsRequest $request): JsonResponse
    {
        $context = $this->editable($request);
        $this->settings->update($context->organization, $request->validated(), $context->user);
        PlanOrganizationReminders::dispatch($context->organization->id);

        return ApiResponse::success($this->payload($context), __('hearings.reminder_settings_saved'));
    }

    /** DELETE /api/v1/reminder-settings — back to the defaults. */
    public function destroy(Request $request): JsonResponse
    {
        $context = $this->editable($request);
        $this->settings->reset($context->organization);
        PlanOrganizationReminders::dispatch($context->organization->id);

        return ApiResponse::success($this->payload($context), __('hearings.reminder_settings_reset'));
    }

    private function editable(Request $request): PracticeContext
    {
        $context = $this->practice->context($request->user());
        if (! $context->can(ChamberPermission::ReminderSettings)) {
            ApiAbort::with(__('hearings.reminder_settings_forbidden'), 'forbidden', 403);
        }

        return $context;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(PracticeContext $context): array
    {
        return [
            'settings' => $this->settings->for($context->organization),
            'defaults' => $this->settings->defaults(),
            'limits' => [
                'max_offsets' => (int) config('legalworkspace.reminders.max_offsets'),
                'max_days_before' => (int) config('legalworkspace.reminders.max_days_before'),
            ],
            'can_edit' => $context->can(ChamberPermission::ReminderSettings),
        ];
    }
}
