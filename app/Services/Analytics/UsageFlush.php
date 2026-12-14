<?php

namespace App\Services\Analytics;

use App\Enums\PlatformRole;
use App\Enums\UsageFeature;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Writes the usage buffer (UsageBuffer) to `user_activity_days`, `feature_usage_users` and `feature_usage_daily`, and prunes
 * them after the retention period (Phase 17, D14). Run by `legalworkspace:flush-usage-analytics` (every five minutes) and
 * before the admin usage reports are read. Idempotent: activity rows are unique per user, day and platform; per-user feature
 * rows are unique per day, feature and user; event counts leave the cache atomically.
 */
final class UsageFlush
{
    public function __construct(private readonly UsageBuffer $buffer) {}

    /** @return array{activity: int, features: int} rows written / updated */
    public function flush(): array
    {
        $result = ['activity' => 0, 'features' => 0];
        $lock = Cache::lock('analytics:flush', 120);
        if (! $lock->get()) {
            return $result;
        }
        try {
            $today = CarbonImmutable::now(UsageTracking::timezone());
            foreach ([$today->subDay()->toDateString(), $today->toDateString()] as $date) {
                $entries = $this->buffer->drain($date);
                if ($entries === []) {
                    continue;
                }
                $result['activity'] += $this->writeActivity($date, array_filter($entries, fn ($e) => ($e['t'] ?? '') === 'a'));
                $result['features'] += $this->writeFeatures($date, array_filter($entries, fn ($e) => ($e['t'] ?? '') === 'f'));
            }
        } finally {
            $lock->release();
        }

        return $result;
    }

    /** Deletes analytics rows older than the retention period. @return int rows deleted */
    public function prune(): int
    {
        $days = max(1, (int) config('legalworkspace.analytics.retention_days', 400));
        $cutoff = CarbonImmutable::now(UsageTracking::timezone())->subDays($days)->toDateString();
        $deleted = 0;
        foreach (['user_activity_days', 'feature_usage_users', 'feature_usage_daily'] as $table) {
            $deleted += DB::table($table)->where('date', '<', $cutoff)->delete();
        }

        return $deleted;
    }

    /** @param  array<int, array<string, int|string>>  $entries */
    private function writeActivity(string $date, array $entries): int
    {
        $pairs = [];
        foreach ($entries as $e) {
            $platform = (string) ($e['p'] ?? '');
            if (in_array($platform, UsageTracking::PLATFORMS, true)) {
                $pairs[(int) $e['u'].'|'.$platform] = [(int) $e['u'], $platform];
            }
        }
        $existing = $this->existingUsers(array_column($pairs, 0));
        $now = now();
        $rows = [];
        foreach ($pairs as [$userId, $platform]) {
            if (isset($existing[$userId])) {
                $rows[] = ['user_id' => $userId, 'date' => $date, 'platform' => $platform, 'created_at' => $now];
            }
        }
        $written = 0;
        foreach (array_chunk($rows, 500) as $chunk) {
            $written += DB::table('user_activity_days')->insertOrIgnore($chunk);
        }

        return $written;
    }

    /** @param  array<int, array<string, int|string>>  $entries */
    private function writeFeatures(string $date, array $entries): int
    {
        $pairs = [];
        foreach ($entries as $e) {
            $feature = (string) ($e['f'] ?? '');
            if (UsageFeature::tryFrom($feature) !== null) {
                $pairs[(int) $e['u'].'|'.$feature] = [(int) $e['u'], $feature];
            }
        }
        if ($pairs === []) {
            return 0;
        }
        $userIds = array_values(array_unique(array_column($pairs, 0)));
        $existing = $this->existingUsers($userIds);
        $roles = $this->roles($userIds);
        $plans = $this->planCodes($userIds);
        $now = now();

        $rows = [];
        foreach ($pairs as [$userId, $feature]) {
            if (isset($existing[$userId])) {
                $rows[] = [
                    'date' => $date, 'feature' => $feature, 'user_id' => $userId, 'role' => $roles[$userId] ?? '',
                    'plan_code' => $plans[$userId] ?? '', 'events' => 0, 'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('feature_usage_users')->insertOrIgnore($chunk);
        }

        $touched = [];
        foreach ($pairs as [$userId, $feature]) {
            $events = $this->buffer->takeEvents($date, $feature, $userId);
            if ($events > 0 && isset($existing[$userId])) {
                DB::table('feature_usage_users')->where(['date' => $date, 'feature' => $feature, 'user_id' => $userId])
                    ->update(['events' => DB::raw('events + '.(int) $events), 'updated_at' => $now]);
            }
            $touched[$feature] = true;
        }

        // Counters per day, feature, role and plan, derived from the per-user rows of the touched features.
        $groups = DB::table('feature_usage_users')->where('date', $date)->whereIn('feature', array_keys($touched))
            ->selectRaw('feature, role, plan_code, SUM(events) as events, COUNT(*) as users')
            ->groupBy('feature', 'role', 'plan_code')->get();
        $daily = $groups->map(fn ($g) => [
            'date' => $date, 'feature' => $g->feature, 'role' => (string) $g->role, 'plan_code' => (string) $g->plan_code,
            'events' => (int) $g->events, 'users' => (int) $g->users, 'created_at' => $now, 'updated_at' => $now,
        ])->all();
        if ($daily !== []) {
            DB::table('feature_usage_daily')->upsert($daily, ['date', 'feature', 'role', 'plan_code'], ['events', 'users', 'updated_at']);
        }

        return count($daily);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, true>
     */
    private function existingUsers(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_fill_keys(DB::table('users')->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all(), true);
    }

    /**
     * The product role of each user (advocate | client | super_admin), from the permission tables in one query.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function roles(array $ids): array
    {
        $rows = DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', (new User)->getMorphClass())
            ->whereIn('model_has_roles.model_id', $ids)
            ->whereIn('roles.name', [PlatformRole::Advocate->value, PlatformRole::Client->value, PlatformRole::SuperAdmin->value])
            ->get(['model_has_roles.model_id as user_id', 'roles.name']);
        $priority = [PlatformRole::Advocate->value => 3, PlatformRole::Client->value => 2, PlatformRole::SuperAdmin->value => 1];
        $out = [];
        foreach ($rows as $row) {
            $current = $out[(int) $row->user_id] ?? null;
            if ($current === null || $priority[$row->name] > $priority[$current]) {
                $out[(int) $row->user_id] = $row->name;
            }
        }

        return $out;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function planCodes(array $ids): array
    {
        return AnalyticsQueries::paidPlanCodes($ids, now());
    }
}
