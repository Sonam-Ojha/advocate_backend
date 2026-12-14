<?php

namespace App\Services\Chambers;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One member's activity history inside one chamber (Phase 08): chamber audit
 * entries where they acted or were the subject, plus the case and document
 * activity they performed on this chamber's cases. Newest first, cursor
 * pagination by timestamp ("before"). Other practices are never included.
 */
class MemberActivityFeed
{
    /** @return array{items: array<int, array<string, mixed>>, next_before: string|null} */
    public function for(Organization $organization, User $member, ?string $before): array
    {
        $limit = max(1, (int) config('legalworkspace.chambers.activity_per_page', 30));
        $cursor = $this->cursor($before);
        $orgId = $organization->id;

        $chamber = DB::table('chamber_activities')
            ->leftJoin('users as subject', 'subject.id', '=', 'chamber_activities.subject_user_id')
            ->where('chamber_activities.organization_id', $orgId)
            ->where(fn ($w) => $w->where('chamber_activities.actor_id', $member->id)->orWhere('chamber_activities.subject_user_id', $member->id))
            ->when($cursor, fn ($q) => $q->where('chamber_activities.created_at', '<', $cursor))
            ->orderByDesc('chamber_activities.created_at')->orderByDesc('chamber_activities.id')
            ->limit($limit)
            ->get([
                'chamber_activities.type', 'chamber_activities.properties', 'chamber_activities.created_at as at',
                'chamber_activities.subject_type', 'chamber_activities.subject_uuid', 'chamber_activities.subject_label',
                'subject.uuid as subject_user_uuid', 'subject.name as subject_user_name',
            ])
            ->map(fn ($row) => [
                'source' => 'chamber',
                'type' => $row->type,
                'case' => $row->subject_type === 'case' ? ['uuid' => $row->subject_uuid, 'title' => $row->subject_label] : null,
                'document' => null,
                'subject_user' => $row->subject_user_uuid ? ['uuid' => $row->subject_user_uuid, 'name' => $row->subject_user_name] : null,
                'properties' => $this->json($row->properties),
                'at' => $row->at,
            ]);

        $case = DB::table('case_activities')
            ->join('cases', 'cases.id', '=', 'case_activities.case_id')
            ->where('cases.organization_id', $orgId)
            ->where('case_activities.actor_id', $member->id)
            ->when($cursor, fn ($q) => $q->where('case_activities.created_at', '<', $cursor))
            ->orderByDesc('case_activities.created_at')->orderByDesc('case_activities.id')
            ->limit($limit)
            ->get(['case_activities.type', 'case_activities.title', 'case_activities.properties', 'case_activities.created_at as at', 'cases.uuid as case_uuid', 'cases.title as case_title'])
            ->map(fn ($row) => [
                'source' => 'case',
                'type' => $row->type,
                'case' => ['uuid' => $row->case_uuid, 'title' => $row->case_title],
                'document' => null,
                'subject_user' => null,
                // Timeline events typed by an advocate keep their title in its own column.
                'properties' => $row->title !== null ? [...($this->json($row->properties) ?? []), 'title' => $row->title] : $this->json($row->properties),
                'at' => $row->at,
            ]);

        $document = DB::table('document_activities')
            ->join('cases', 'cases.id', '=', 'document_activities.case_id')
            ->join('documents', 'documents.id', '=', 'document_activities.document_id')
            ->where('cases.organization_id', $orgId)
            ->where('document_activities.actor_id', $member->id)
            ->when($cursor, fn ($q) => $q->where('document_activities.created_at', '<', $cursor))
            ->orderByDesc('document_activities.created_at')->orderByDesc('document_activities.id')
            ->limit($limit)
            ->get([
                'document_activities.type', 'document_activities.properties', 'document_activities.created_at as at',
                'cases.uuid as case_uuid', 'cases.title as case_title', 'documents.uuid as document_uuid', 'documents.title as document_title',
            ])
            ->map(fn ($row) => [
                'source' => 'document',
                'type' => $row->type,
                'case' => ['uuid' => $row->case_uuid, 'title' => $row->case_title],
                'document' => ['uuid' => $row->document_uuid, 'title' => $row->document_title],
                'subject_user' => null,
                'properties' => $this->json($row->properties),
                'at' => $row->at,
            ]);

        $all = $chamber->concat($case)->concat($document)
            ->map(fn (array $item) => [...$item, 'at' => Carbon::parse($item['at'])])
            ->sortByDesc(fn (array $item) => $item['at']->getTimestamp())
            ->values();
        $page = $all->take($limit);
        $more = $all->count() > $limit;
        $next = null;
        if ($more) {
            // Timestamps have one-second precision: leave the items of the boundary second for
            // the next page (cursor = that second + 1, compared with "<"), unless the whole page
            // shares one second.
            $boundary = $page->last()['at']->getTimestamp();
            $trimmed = $page->filter(fn (array $item) => $item['at']->getTimestamp() > $boundary)->values();
            if ($trimmed->isNotEmpty()) {
                $page = $trimmed;
                $next = Carbon::createFromTimestamp($boundary + 1)->utc()->toIso8601String();
            } else {
                $next = $page->last()['at']->toIso8601String();
            }
        }

        return [
            'items' => $page->map(fn (array $item) => [
                'source' => $item['source'],
                'type' => $item['type'],
                'case' => $item['case'],
                'document' => $item['document'],
                'subject_user' => $item['subject_user'],
                'properties' => $item['properties'],
                'created_at' => $item['at']->toIso8601String(),
            ])->all(),
            'next_before' => $next,
        ];
    }

    private function cursor(?string $before): ?string
    {
        if ($before === null || $before === '') {
            return null;
        }
        try {
            return Carbon::parse($before)->utc()->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private function json(?string $value): ?array
    {
        if ($value === null) {
            return null;
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : null;
    }
}
