<?php

namespace App\Http\Controllers\Api\V1\Chat;

use App\Enums\PresenceVisibility;
use App\Enums\ReportReason;
use App\Enums\ReportSubject;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Messaging\ChatPayloads;
use App\Services\Messaging\Presence;
use App\Services\Moderation\Reports;
use App\Support\Api\ApiResponse;
use App\Support\UploadLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A person's chat privacy (last seen, read receipts), blocked people and reports (Phase 14).
 */
class ChatSettingsController extends Controller
{
    public function __construct(
        private readonly Presence $presence,
        private readonly ChatPayloads $payloads,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->settingsPayload($request->user()));
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'last_seen_visibility' => ['sometimes', Rule::in(PresenceVisibility::values())],
            'read_receipts' => ['sometimes', 'boolean'],
        ]);
        $this->presence->update($request->user(), $data);

        return ApiResponse::success($this->settingsPayload($request->user()));
    }

    public function blocks(Request $request): JsonResponse
    {
        $rows = UserBlock::query()->where('blocker_id', $request->user()->id)->with('blocked.roles')->orderByDesc('id')->get();

        return ApiResponse::success(['items' => $rows->map(fn (UserBlock $b) => $this->payloads->person($b->blocked)
            + ['blocked_at' => $b->created_at?->toIso8601String()])->values()]);
    }

    public function block(Request $request): JsonResponse
    {
        $data = $request->validate(['user' => ['required', 'uuid']]);
        $me = $request->user();
        $user = User::query()->where('uuid', $data['user'])->where('id', '!=', $me->id)->firstOrFail();
        UserBlock::query()->firstOrCreate(['blocker_id' => $me->id, 'blocked_id' => $user->id]);

        return ApiResponse::success(null, status: 201);
    }

    public function unblock(Request $request, string $user): JsonResponse
    {
        $target = User::query()->where('uuid', $user)->firstOrFail();
        UserBlock::query()->where('blocker_id', $request->user()->id)->where('blocked_id', $target->id)->delete();

        return ApiResponse::success(null);
    }

    public function report(Request $request, Reports $reports): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(ReportSubject::values())],
            'id' => ['required', 'uuid'],
            'reason' => ['required', Rule::in(ReportReason::values())],
            'details' => ['nullable', 'string', 'max:1000'],
        ]);
        $report = $reports->create($request->user(), ReportSubject::from($data['type']), $data['id'], ReportReason::from($data['reason']), $data['details'] ?? null);

        return ApiResponse::success(['uuid' => $report->uuid], __('moderation.reported'), 201);
    }

    /** @return array<string, mixed> */
    private function settingsPayload(User $user): array
    {
        $settings = $this->presence->settings($user);

        return [
            'last_seen_visibility' => ($settings->last_seen_visibility ?? PresenceVisibility::Contacts)->value,
            'read_receipts' => (bool) ($settings->read_receipts ?? true),
            'reactions' => config('legalworkspace.messaging.reactions'),
            'limits' => [
                'max_files' => (int) config('legalworkspace.messaging.max_files'),
                'max_upload_mb' => UploadLimits::mb('chat'),
                'max_length' => (int) config('legalworkspace.messaging.max_length'),
                'edit_minutes' => (int) config('legalworkspace.messaging.edit_minutes'),
                'voice_max_seconds' => (int) config('legalworkspace.messaging.voice_max_seconds'),
                'types' => array_keys(config('legalworkspace.messaging.types')),
            ],
        ];
    }
}
