<?php

namespace App\Console\Commands;

use App\Enums\AdminStatus;
use App\Enums\ComplimentaryType;
use App\Enums\PlatformRole;
use App\Models\ComplimentaryAccess;
use App\Models\PlatformAdmin;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Admin\AdminAudit;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\ComplimentaryAccessManager;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The Owner Admin's own access as an advocate (owner decision 2026-12-13, KNOWN_ISSUES #184). No admin may grant or change
 * access for their own account in the console, the Owner Admin included; when the owner also practises, the server operator
 * sets a **system entitlement** here: a complimentary row with `system = true`, made without an acting user, which the
 * console shows but cannot change, extend, revoke or reactivate. Every step needs a reason and is written to the billing
 * audit log and the admin audit log ("[server]"). Only the current Owner Admin's account, only an active advocate account;
 * never creates accounts. Actions: show (default), grant, change, revoke.
 */
class OwnerEntitlement extends Command
{
    protected $signature = 'legalworkspace:owner-entitlement
        {action=show : show | grant | change | revoke}
        {--type= : lifetime | temporary (grant, change)}
        {--until= : Last day of temporary access, YYYY-MM-DD in the billing timezone}
        {--plan= : Plan code whose entitlements apply (default: every feature without limits)}
        {--reason= : Why (required for grant, change and revoke; asked when omitted)}';

    protected $description = "Show or set the Owner Admin's system entitlement as an advocate (server only, audited)";

    public function handle(ComplimentaryAccessManager $manager, BillingSettings $settings, AdminAudit $audit): int
    {
        $action = (string) $this->argument('action');
        if (! in_array($action, ['show', 'grant', 'change', 'revoke'], true)) {
            $this->error('Unknown action. Use show, grant, change or revoke.');

            return self::FAILURE;
        }

        $owner = PlatformAdmin::query()->with('user')->where('owner_slot', 1)->first();
        $user = $owner?->user;
        if ($owner === null || $user === null || $owner->status !== AdminStatus::Active || ! $user->isActive()) {
            $this->error('There is no active Owner Admin. Nothing changed.');

            return self::FAILURE;
        }
        if (! $user->hasRole(PlatformRole::Advocate->value)) {
            $this->error('The Owner Admin has no advocate account, so there is no advocate access to set. Nothing changed.');

            return self::FAILURE;
        }

        $current = $manager->current($user);
        if ($action === 'show') {
            $this->line($current === null ? 'No complimentary access.' : sprintf('%s access, %s, %s.',
                $current->system ? 'System' : 'Console', $current->type->value,
                $current->expires_at === null ? 'no end date' : 'until '.$settings->displayDate($current->expires_at)));

            return self::SUCCESS;
        }

        $reason = trim((string) ($this->option('reason') ?: $this->ask('Reason')));
        if (mb_strlen($reason) < 3) {
            $this->error('A reason is required. Nothing changed.');

            return self::FAILURE;
        }

        if ($action === 'revoke') {
            if ($current === null || ! $current->system) {
                $this->error('The Owner Admin has no current system entitlement. Nothing changed.');

                return self::FAILURE;
            }

            return $this->confirmAndRun('Revoke the system entitlement?', function () use ($manager, $audit, $current, $user, $reason) {
                $before = $this->snapshot($current);
                $manager->revoke($current->load('user'), $reason, null);
                $audit->record('billing.owner_entitlement.revoked', 'complimentary', ['type' => 'user', 'uuid' => $user->uuid],
                    $before, null, '[server] '.$reason, actor: null);
            });
        }

        [$type, $until, $plan] = $this->terms($settings);
        if ($type === null) {
            return self::FAILURE;
        }

        if ($action === 'grant') {
            if ($current !== null) {
                $this->error($current->system
                    ? 'A system entitlement already exists. Use "change" or "revoke". Nothing changed.'
                    : 'The Owner Admin has complimentary access from the console; revoke it there first. Nothing changed.');

                return self::FAILURE;
            }

            return $this->confirmAndRun('Grant the system entitlement?', function () use ($manager, $audit, $user, $type, $until, $plan, $reason) {
                $access = $manager->grant($user, $type, $until, $reason, null, $plan, system: true);
                $audit->record('billing.owner_entitlement.granted', 'complimentary', ['type' => 'user', 'uuid' => $user->uuid],
                    null, $this->snapshot($access), '[server] '.$reason, actor: null);
            });
        }

        if ($current === null || ! $current->system) {
            $this->error('The Owner Admin has no current system entitlement to change. Nothing changed.');

            return self::FAILURE;
        }

        return $this->confirmAndRun('Change the system entitlement?', function () use ($manager, $audit, $current, $user, $type, $until, $plan, $reason) {
            $before = $this->snapshot($current);
            $access = $manager->change($current->load(['user', 'plan']), $type, $until, $reason, null, $this->option('plan') === null ? false : $plan);
            $audit->record('billing.owner_entitlement.changed', 'complimentary', ['type' => 'user', 'uuid' => $user->uuid],
                $before, $this->snapshot($access), '[server] '.$reason, actor: null);
        });
    }

    /** @return array{0: ?ComplimentaryType, 1: ?CarbonImmutable, 2: ?SubscriptionPlan} */
    private function terms(BillingSettings $settings): array
    {
        $type = ComplimentaryType::tryFrom((string) $this->option('type'));
        if ($type === null) {
            $this->error('--type must be lifetime or temporary. Nothing changed.');

            return [null, null, null];
        }
        $until = null;
        if ($type === ComplimentaryType::Temporary) {
            $date = (string) $this->option('until');
            $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? CarbonImmutable::createFromFormat('Y-m-d', $date, $settings->timezone()) : false;
            if ($parsed === false || $parsed->format('Y-m-d') !== $date || $parsed->endOfDay()->isPast()) {
                $this->error('--until must be a date (YYYY-MM-DD) from today on. Nothing changed.');

                return [null, null, null];
            }
            $until = $parsed->endOfDay()->utc();
        }
        $plan = null;
        if ($this->option('plan') !== null) {
            $plan = SubscriptionPlan::query()->where('code', (string) $this->option('plan'))->whereNull('archived_at')->first();
            if ($plan === null) {
                $this->error('No plan with that code (archived plans cannot be used). Nothing changed.');

                return [null, null, null];
            }
        }

        return [$type, $until, $plan];
    }

    private function confirmAndRun(string $question, callable $run): int
    {
        if (! $this->confirm($question, false)) {
            $this->warn('Nothing changed.');

            return self::FAILURE;
        }
        DB::transaction($run);
        $this->info('Done. Recorded in the billing and admin audit logs.');

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function snapshot(ComplimentaryAccess $access): array
    {
        return [
            'uuid' => $access->uuid,
            'type' => $access->type->value,
            'expires_at' => $access->expires_at?->toIso8601String(),
            'plan' => $access->plan?->code,
            'system' => true,
        ];
    }
}
