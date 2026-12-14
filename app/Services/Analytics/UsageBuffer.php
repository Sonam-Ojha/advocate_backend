<?php

namespace App\Services\Analytics;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Cache-side buffer of the usage tracking (Phase 17, D14). Requests only touch the cache (no database query), so the tracking
 * never adds a query to an API call; `UsageFlush` writes the buffer to the database every few minutes.
 *
 * Keys (prefix `analytics:`), all with a TTL of a few days:
 *  - `act:{date}:{platform}:{user}`   "activity already recorded today" flag;
 *  - `ev:{date}:{feature}:{user}`     the user's pending event count for the feature (the flush moves it to the database);
 *  - `fd:{date}:{feature}:{user}`     "pending events are queued" marker (removed by the flush before it reads the count);
 *  - `q:{date}:n` / `q:{date}:{i}`    a numbered queue of small entries (`a` activity, `f` feature) for the flush;
 *  - `q:{date}:done`                  how far the flush has read the queue.
 * Entries hold a user id, a platform or a feature key: never a record id, text or request data.
 */
final class UsageBuffer
{
    public const TTL_SECONDS = 3 * 86400;

    /** Attempts before the flush skips a queue slot whose entry never arrived (a crashed request). */
    private const MISSING_ATTEMPTS = 3;

    public function store(): Repository
    {
        return Cache::store();
    }

    public function activityFlag(string $date, string $platform, int $userId): bool
    {
        return $this->store()->add("analytics:act:{$date}:{$platform}:{$userId}", 1, self::TTL_SECONDS);
    }

    public function countEvent(string $date, string $feature, int $userId): void
    {
        $store = $this->store();
        $counter = "analytics:ev:{$date}:{$feature}:{$userId}";
        $store->add($counter, 0, self::TTL_SECONDS); // sets the TTL; increment keeps it
        $store->increment($counter);
        if ($store->add("analytics:fd:{$date}:{$feature}:{$userId}", 1, self::TTL_SECONDS)) {
            $this->push($date, ['t' => 'f', 'u' => $userId, 'f' => $feature]);
        }
    }

    /** @param  array<string, int|string>  $entry */
    public function push(string $date, array $entry): void
    {
        $store = $this->store();
        $store->add("analytics:q:{$date}:n", 0, self::TTL_SECONDS);
        $i = (int) $store->increment("analytics:q:{$date}:n");
        $store->put("analytics:q:{$date}:{$i}", $entry, self::TTL_SECONDS);
    }

    /**
     * Reads the entries queued for $date since the last drain and marks them read.
     *
     * @return list<array<string, int|string>>
     */
    public function drain(string $date): array
    {
        $store = $this->store();
        $n = (int) $store->get("analytics:q:{$date}:n", 0);
        $done = (int) $store->get("analytics:q:{$date}:done", 0);
        $entries = [];
        $last = $done;
        for ($i = $done + 1; $i <= $n; $i++) {
            $entry = $store->get("analytics:q:{$date}:{$i}");
            if (! is_array($entry)) {
                // The slot number was taken but the entry is not there yet: wait for it a few runs, then skip it.
                $missKey = "analytics:q:{$date}:miss:{$i}";
                $store->add($missKey, 0, self::TTL_SECONDS);
                if ((int) $store->increment($missKey) < self::MISSING_ATTEMPTS) {
                    break;
                }
            } else {
                $entries[] = $entry;
            }
            $last = $i;
        }
        if ($last > $done) {
            $store->put("analytics:q:{$date}:done", $last, self::TTL_SECONDS);
            for ($i = $done + 1; $i <= $last; $i++) {
                $store->forget("analytics:q:{$date}:{$i}");
            }
        }

        return $entries;
    }

    /** Moves the pending event count of one user and feature out of the cache (no increment is lost). */
    public function takeEvents(string $date, string $feature, int $userId): int
    {
        $store = $this->store();
        // Remove the marker first: an event counted after this line queues a new entry, so it is taken by a later flush.
        $store->forget("analytics:fd:{$date}:{$feature}:{$userId}");
        $counter = "analytics:ev:{$date}:{$feature}:{$userId}";
        $value = (int) $store->get($counter, 0);
        if ($value > 0) {
            $store->decrement($counter, $value);
        }

        return $value;
    }
}
