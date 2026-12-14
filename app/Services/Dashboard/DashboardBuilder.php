<?php

namespace App\Services\Dashboard;

use App\Enums\DashboardModule;
use App\Http\Resources\NotificationResource;
use App\Models\User;
use App\Services\Features\FeatureGate;
use Illuminate\Http\Request;

/**
 * Shared pieces of the role dashboards.
 *
 * Every widget has the same shape:
 *   { "status": "ready", "module": null, "data": {...} }        real data (possibly empty)
 *   { "status": "unavailable", "module": "cases", "data": null }  module not built yet
 *
 * When a module is built, its widget switches from unavailable() to ready()
 * with a real, tenant-scoped query; the apps already handle both shapes.
 */
abstract class DashboardBuilder
{
    /** Notifications shown on a dashboard (the full list is /account/notifications). */
    public const NOTIFICATION_LIMIT = 5;

    /**
     * @return array<string, mixed>
     */
    abstract public function build(User $user, Request $request): array;

    /**
     * @param  array<string, mixed>  $data
     * @return array{status: string, module: null, data: array<string, mixed>}
     */
    protected function ready(array $data): array
    {
        return ['status' => 'ready', 'module' => null, 'data' => $data];
    }

    /**
     * @return array{status: string, module: string, data: null}
     */
    protected function unavailable(DashboardModule $module): array
    {
        return ['status' => 'unavailable', 'module' => $module->value, 'data' => null];
    }

    /**
     * @return array<string, mixed>
     */
    protected function notifications(User $user, Request $request): array
    {
        $items = $user->notifications()->limit(self::NOTIFICATION_LIMIT)->get();

        return $this->ready([
            'unread_count' => $user->unreadNotifications()->count(),
            'items' => NotificationResource::collection($items)->resolve($request),
        ]);
    }

    /**
     * Messages (Phase 15): unread total and the latest conversations' names, never message text.
     *
     * @return array<string, mixed>
     */
    protected function messages(User $user): array
    {
        if (! app(FeatureGate::class)->enabled('messaging', $user)) {
            return $this->unavailable(DashboardModule::Messaging);
        }

        return $this->ready(app(MessagesWidget::class)->data($user));
    }

    /**
     * Account setup checklist from the user's real profile. Only items the
     * user can complete today (in Settings) are listed.
     *
     * @return array<string, mixed>
     */
    protected function accountSetup(User $user, bool $advocate): array
    {
        $items = [
            ['key' => 'email', 'done' => filled($user->email)],
            ['key' => 'password', 'done' => $user->hasPassword()],
        ];

        if ($advocate) {
            $profile = $user->advocateProfile;
            $items[] = ['key' => 'enrollment_number', 'done' => filled($profile?->enrollment_number)];
            $items[] = ['key' => 'bar_council', 'done' => filled($profile?->bar_council)];
        }

        return $this->ready([
            'completed' => count(array_filter($items, fn (array $item) => $item['done'])),
            'total' => count($items),
            'items' => $items,
        ]);
    }
}
