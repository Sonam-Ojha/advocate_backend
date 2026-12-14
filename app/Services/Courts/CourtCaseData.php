<?php

namespace App\Services\Courts;

/**
 * What a provider returned about one case, already cleaned: plain strings,
 * Y-m-d dates, and the hearing and order lines with a stable reference each.
 */
final class CourtCaseData
{
    /**
     * @param  array<string, string|null>  $fields  CourtCaseTracking::FIELDS => value
     * @param  array<int, array{ref: string, date: string, title: ?string, details: ?string, next_date: ?string, judge: ?string}>  $hearings
     * @param  array<int, array{ref: string, date: string, title: ?string, details: ?string, judge: ?string, url: ?string}>  $orders
     */
    public function __construct(
        public readonly array $fields,
        public readonly array $hearings = [],
        public readonly array $orders = [],
    ) {}
}
