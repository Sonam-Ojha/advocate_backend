<?php

namespace Tests\Feature\Phase19\System;

use App\Enums\NotificationChannel;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Services\Platform\AppSettings;
use App\Services\System\Probes\SystemProbe;

/** Phase 19 group B2 fixtures (use with AdminTestHelpers + AuthTestHelpers + PracticeTestHelpers). */
trait SystemTestHelpers
{
    protected FakeSystemProbe $probe;

    protected function setUpSystem(): void
    {
        $this->setUpAuth();
        $this->probe = new FakeSystemProbe;
        $this->app->instance(SystemProbe::class, $this->probe);
        app(AppSettings::class)->flush();
    }

    /** An admin of the `system` module (view + edit). */
    protected function systemAdmin(): User
    {
        return $this->adminWith(['system.view', 'system.edit']);
    }

    /** In-app notifications of $kind (optionally for one user). */
    protected function notices(string $kind, ?User $to = null): int
    {
        return NotificationDelivery::query()->where('kind', $kind)->where('channel', NotificationChannel::InApp->value)
            ->when($to !== null, fn ($q) => $q->where('user_id', $to->id))->count();
    }
}
