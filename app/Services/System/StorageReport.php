<?php

namespace App\Services\System;

use App\Enums\BackupStatus;
use App\Services\System\Probes\SystemProbe;
use App\Support\UploadLimits;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Storage management (Phase 19, D10; docs/SYSTEM_OPERATIONS.md). Totals by area come from the database (the size recorded with
 * each file), the volume and log figures from SystemProbe. The largest practices list names, counts and bytes only. `scan()`
 * compares the files on the private disks with their records and **reports** orphans (files without a record) and missing files
 * (records without a file); it never deletes anything.
 */
class StorageReport
{
    /** area => [table, size column, extra where]; a table that does not exist is skipped. */
    private const AREAS = [
        'documents' => ['document_versions', 'size_bytes', null],
        'chat_files' => ['message_attachments', 'size_bytes', null],
        'community_files' => ['community_post_attachments', 'size_bytes', null],
        'referral_files' => ['case_referral_files', 'size_bytes', null],
        'finance_files' => ['finance_entry_files', 'size_bytes', null],
        'verification_files' => ['advocate_verification_documents', 'size_bytes', null],
        'support_attachments' => ['support_ticket_attachments', 'size_bytes', null],
        'report_files' => ['report_runs', 'file_size', 'file_path'],
        'backups' => ['backup_runs', 'size_bytes', 'backups'],
    ];

    /** Tables that point at files: [table, disk column or fixed disk config key, path column, extra condition]. */
    private const FILE_SOURCES = [
        ['document_versions', 'disk', 'path', null],
        ['message_attachments', 'disk', 'path', null],
        ['community_post_attachments', 'disk', 'path', null],
        ['case_referral_files', 'disk', 'path', null],
        ['finance_entry_files', 'disk', 'path', null],
        ['advocate_verification_documents', 'disk', 'path', null],
        ['support_ticket_attachments', 'disk', 'path', null],
        ['advocate_network_profiles', 'photo_disk', 'photo_path', null],
        ['conversations', 'photo_disk', 'photo_path', null],
        ['report_runs', 'config:legalworkspace.reports.disk', 'file_path', null],
        ['backup_runs', 'disk', 'path', 'backups'],
    ];

    private const LAST_SCAN = 'legalworkspace:system:storage-scan';

    public function __construct(private readonly SystemProbe $probe) {}

    /** @return array<string, mixed> */
    public function overview(): array
    {
        $space = $this->probe->diskSpace(storage_path());
        $areas = [];
        foreach (self::AREAS as $area => [$table, $column, $extra]) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $query = DB::table($table);
            if ($extra === 'file_path') {
                $query->whereNotNull('file_path');
            } elseif ($extra === 'backups') {
                $query->where('status', BackupStatus::Succeeded->value)->whereNull('pruned_at');
            }
            $row = $query->selectRaw("count(*) as files, coalesce(sum({$column}), 0) as bytes")->first();
            $areas[$area] = ['files' => (int) $row->files, 'bytes' => (int) $row->bytes];
        }

        return [
            'volume' => $space === null ? null : [
                'total_bytes' => $space['total'],
                'free_bytes' => $space['free'],
                'used_bytes' => max(0, $space['total'] - $space['free']),
                'free_percent' => round($space['free'] / $space['total'] * 100, 1),
            ],
            'areas' => $areas,
            'total_bytes' => array_sum(array_column($areas, 'bytes')),
            'largest_practices' => $this->largestPractices(),
            'logs_bytes' => $this->probe->directorySize(storage_path('logs')),
            'upload_limits' => UploadLimits::all(),
            'last_scan' => $this->lastScan(),
        ];
    }

    /** @return list<array{name: string, documents: int, versions: int, bytes: int}> */
    public function largestPractices(): array
    {
        if (! Schema::hasTable('document_versions')) {
            return [];
        }

        return DB::table('document_versions')
            ->join('documents', 'documents.id', '=', 'document_versions.document_id')
            ->join('organizations', 'organizations.id', '=', 'documents.organization_id')
            ->groupBy('organizations.id', 'organizations.name')
            ->selectRaw('organizations.name as name, count(distinct documents.id) as documents, count(document_versions.id) as versions, coalesce(sum(document_versions.size_bytes), 0) as bytes')
            ->orderByDesc('bytes')
            ->limit(max(1, (int) config('legalworkspace.system.storage.largest_practices', 10)))
            ->get()
            ->map(fn ($r) => ['name' => (string) $r->name, 'documents' => (int) $r->documents, 'versions' => (int) $r->versions, 'bytes' => (int) $r->bytes])
            ->all();
    }

    /**
     * Compares each private disk with the records that point into it. Reports only; nothing is deleted.
     *
     * @return array{scanned_at: string, disks: array<string, array{files: int, orphans: int, orphan_bytes: int, missing: int, error?: string}>, orphans: int, orphan_bytes: int, missing: int}
     */
    public function scan(): array
    {
        $disks = array_values(array_unique(array_filter([
            ...(array) config('legalworkspace.system.storage.scan_disks'),
            (string) config('legalworkspace.messaging.disk'),
            (string) config('legalworkspace.system.backups.disk'),
        ])));
        $known = $this->knownPaths();
        $result = ['scanned_at' => now()->toIso8601String(), 'disks' => [], 'orphans' => 0, 'orphan_bytes' => 0, 'missing' => 0];
        foreach ($disks as $name) {
            if (config("filesystems.disks.{$name}") === null) {
                continue;
            }
            try {
                $disk = Storage::disk($name);
                $paths = $known[$name] ?? [];
                $files = 0;
                $orphans = 0;
                $bytes = 0;
                $present = [];
                foreach ($disk->allFiles() as $path) {
                    // Temporary work (OCR pages) and hidden files are not records.
                    if (str_starts_with($path, '_') || str_contains($path, '/_') || str_starts_with(basename($path), '.')) {
                        continue;
                    }
                    $files++;
                    $present[$path] = true;
                    if (! isset($paths[$path])) {
                        $orphans++;
                        $bytes += (int) $disk->size($path);
                    }
                }
                $missing = count(array_diff_key($paths, $present));
                $result['disks'][$name] = ['files' => $files, 'orphans' => $orphans, 'orphan_bytes' => $bytes, 'missing' => $missing];
                $result['orphans'] += $orphans;
                $result['orphan_bytes'] += $bytes;
                $result['missing'] += $missing;
            } catch (Throwable $e) {
                Log::warning('Storage scan failed for a disk.', ['disk' => $name, 'error' => class_basename($e)]);
                $result['disks'][$name] = ['files' => 0, 'orphans' => 0, 'orphan_bytes' => 0, 'missing' => 0, 'error' => 'scan_failed'];
            }
        }
        try {
            Cache::forever(self::LAST_SCAN, $result);
        } catch (Throwable) {
            // The result is still returned.
        }

        return $result;
    }

    /** @return array<string, mixed>|null */
    public function lastScan(): ?array
    {
        try {
            $value = Cache::get(self::LAST_SCAN);

            return is_array($value) ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, array<string, true>> disk => path => true */
    private function knownPaths(): array
    {
        $known = [];
        foreach (self::FILE_SOURCES as [$table, $diskColumn, $pathColumn, $extra]) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $fixed = str_starts_with($diskColumn, 'config:') ? (string) config(substr($diskColumn, 7)) : null;
            $query = DB::table($table)->whereNotNull($pathColumn);
            if ($extra === 'backups') {
                $query->whereNull('pruned_at');
            }
            $columns = $fixed === null ? [$diskColumn.' as d', $pathColumn.' as p'] : [$pathColumn.' as p'];
            foreach ($query->select($columns)->cursor() as $row) {
                $disk = $fixed ?? (string) $row->d;
                $known[$disk][(string) $row->p] = true;
            }
        }

        return $known;
    }
}
