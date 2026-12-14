<?php

namespace App\Http\Controllers\Api\V1\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\NotificationPreferencesRequest;
use App\Http\Requests\Account\PushTokenRequest;
use App\Http\Resources\DeliveryResource;
use App\Models\NotificationDelivery;
use App\Models\PushToken;
use App\Services\Notifications\NotificationPreferences;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 07: the signed-in user's notification channels per category, their
 * delivery history and their devices' push tokens (advocates and clients).
 */
class NotificationSettingsController extends Controller
{
    public function __construct(private readonly NotificationPreferences $preferences) {}

    /** GET /api/v1/account/notification-preferences */
    public function preferences(Request $request): JsonResponse
    {
        return ApiResponse::success($this->preferences->payload($request->user()));
    }

    /** PUT /api/v1/account/notification-preferences */
    public function updatePreferences(NotificationPreferencesRequest $request): JsonResponse
    {
        $this->preferences->update($request->user(), $request->validated('categories'));

        return ApiResponse::success($this->preferences->payload($request->user()), __('notifications_api.preferences_saved'));
    }

    /** GET /api/v1/account/notification-deliveries?channel=&status=&page= — newest first. */
    public function deliveries(Request $request): JsonResponse
    {
        $page = NotificationDelivery::query()
            ->where('user_id', $request->user()->id)
            ->when($request->filled('channel'), fn ($q) => $q->where('channel', (string) $request->query('channel')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', (string) $request->query('status')))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(Paginated::perPage($request))
            ->withQueryString();

        return ApiResponse::success(Paginated::make($page, fn (NotificationDelivery $d) => DeliveryResource::make($d)->resolve($request)));
    }

    /** POST /api/v1/account/push-tokens — registers (or moves to this account) a device token. */
    public function storePushToken(PushTokenRequest $request): JsonResponse
    {
        $data = $request->validated();
        PushToken::query()->updateOrCreate(
            ['token' => $data['token']],
            ['user_id' => $request->user()->id, 'platform' => $data['platform'], 'device_name' => $data['device_name'] ?? null, 'last_used_at' => now()],
        );

        return ApiResponse::success(['registered' => true], null, 201);
    }

    /** DELETE /api/v1/account/push-tokens — forgets a device token of this account (sign-out). */
    public function destroyPushToken(PushTokenRequest $request): JsonResponse
    {
        PushToken::query()->where('user_id', $request->user()->id)->where('token', $request->validated('token'))->delete();

        return ApiResponse::success(['registered' => false]);
    }
}
