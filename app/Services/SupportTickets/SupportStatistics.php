<?php

namespace App\Services\SupportTickets;

use App\Enums\SupportTicketCategory;
use App\Enums\SupportTicketStatus;
use App\Models\SupportTicket;
use Illuminate\Support\Carbon;

/**
 * Response-time statistics of support tickets (Phase 16, group C), computed from the ticket timestamps (no stored figures).
 * Over the tickets created in the date range (platform time zone): created, still open, resolved, average first response and
 * average resolution time in seconds, overall and by category. `open_now` counts every unfinished ticket today.
 */
class SupportStatistics
{
    /** @return array<string, mixed> */
    public function between(Carbon $from, Carbon $to): array
    {
        $rows = SupportTicket::query()
            ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->toBase()
            ->select(['category', 'status', 'created_at', 'first_response_at', 'resolved_at'])
            ->orderBy('id')
            ->lazy(1000);

        $blank = fn () => ['created' => 0, 'open' => 0, 'resolved' => 0, 'responded' => 0, 'response_seconds' => 0, 'resolution_seconds' => 0];
        $buckets = ['*' => $blank()];
        foreach (SupportTicketCategory::values() as $category) {
            $buckets[$category] = $blank();
        }
        $unfinished = array_map(fn (SupportTicketStatus $s) => $s->value, SupportTicketStatus::unfinished());

        foreach ($rows as $row) {
            $created = Carbon::parse($row->created_at)->getTimestamp();
            $response = $row->first_response_at === null ? null : max(0, Carbon::parse($row->first_response_at)->getTimestamp() - $created);
            $resolution = $row->resolved_at === null ? null : max(0, Carbon::parse($row->resolved_at)->getTimestamp() - $created);
            foreach (array_unique(['*', (string) $row->category]) as $key) {
                if (! isset($buckets[$key])) {
                    continue;
                }
                $buckets[$key]['created']++;
                if (in_array($row->status, $unfinished, true)) {
                    $buckets[$key]['open']++;
                }
                if ($response !== null) {
                    $buckets[$key]['responded']++;
                    $buckets[$key]['response_seconds'] += $response;
                }
                if ($resolution !== null) {
                    $buckets[$key]['resolved']++;
                    $buckets[$key]['resolution_seconds'] += $resolution;
                }
            }
        }
        $total = $buckets['*'];
        unset($buckets['*']);
        $byCategory = $buckets;

        $shape = fn (array $b) => [
            'created' => $b['created'],
            'open' => $b['open'],
            'resolved' => $b['resolved'],
            'average_first_response_seconds' => $b['responded'] > 0 ? intdiv($b['response_seconds'], $b['responded']) : null,
            'average_resolution_seconds' => $b['resolved'] > 0 ? intdiv($b['resolution_seconds'], $b['resolved']) : null,
        ];

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'open_now' => SupportTicket::query()->whereIn('status', $unfinished)->count(),
            'unassigned_now' => SupportTicket::query()->whereIn('status', $unfinished)->whereNull('assigned_to')->count(),
            'totals' => $shape($total),
            'by_category' => array_map(fn (string $category) => ['category' => $category, ...$shape($byCategory[$category])], array_keys($byCategory)),
        ];
    }
}
