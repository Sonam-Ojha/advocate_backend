<?php

namespace App\Services\Courts;

use App\Enums\CourtDataSource;
use App\Enums\CourtType;
use App\Models\AdminImportPreview;
use App\Models\CauseListItem;
use App\Models\Court;
use App\Models\CourtroomUpdate;
use App\Models\User;
use App\Services\Admin\AdminAudit;
use App\Support\Api\ApiAbort;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Court master data for the Super Admin (Phase 16, D9): the shared `courts` directory (Phase 12) with district, court
 * complex, establishment code, address, pincode and `source` (`manual` for admin entries, `community` for courts added
 * by advocates). Everything is typed by an admin or uploaded as CSV: no court website is fetched and no court API is
 * called. A court that anything refers to (court rooms, cause lists, board reports, cases or hearings naming it) is
 * never deleted, only deactivated.
 */
class CourtMaster
{
    /** CSV header (order free; `name` and `type` required). */
    public const CSV_COLUMNS = ['name', 'type', 'state', 'district', 'city', 'complex_name', 'establishment_code', 'address', 'pincode'];

    public const NEW = 'new';

    public const DUPLICATE = 'duplicate';

    public const INVALID = 'invalid';

    public function __construct(
        private readonly CourtDirectory $directory,
        private readonly AdminAudit $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $filters  q, type, state, district, complex, active (bool), source
     * @return Builder<Court>
     */
    public function query(array $filters): Builder
    {
        $exact = fn (Builder $q, string $column, mixed $value) => $value === '' || $value === null ? $q
            : ($value === 'none' ? $q->whereNull($column) : $q->whereRaw("LOWER({$column}) = ?", [mb_strtolower((string) $value)]));

        return Court::query()
            ->when(($filters['q'] ?? '') !== '', fn (Builder $q) => $q->where(fn (Builder $w) => Like::any($w,
                ['courts.name', 'courts.city', 'courts.district', 'courts.complex_name', 'courts.establishment_code'], (string) $filters['q'])))
            ->when($filters['type'] ?? null, fn (Builder $q, $t) => $q->where('courts.type', $t))
            ->tap(fn (Builder $q) => $exact($q, 'courts.state', $filters['state'] ?? null))
            ->tap(fn (Builder $q) => $exact($q, 'courts.district', $filters['district'] ?? null))
            ->tap(fn (Builder $q) => $exact($q, 'courts.complex_name', $filters['complex'] ?? null))
            ->when(array_key_exists('active', $filters) && $filters['active'] !== null, fn (Builder $q) => $q->where('courts.is_active', (bool) $filters['active']))
            ->when($filters['source'] ?? null, fn (Builder $q, $s) => $s === 'none' ? $q->whereNull('courts.source') : $q->where('courts.source', $s));
    }

    /**
     * Distinct states, the districts of a state, or the complexes of a district, with court counts.
     *
     * @return array{level: string, items: list<array{value: ?string, courts: int, active: int}>}
     */
    public function hierarchy(?string $state, ?string $district): array
    {
        [$level, $column, $filters] = match (true) {
            $state !== null && $district !== null => ['complex', 'complex_name', ['state' => $state, 'district' => $district]],
            $state !== null => ['district', 'district', ['state' => $state]],
            default => ['state', 'state', []],
        };
        $rows = $this->query($filters)->toBase()
            ->selectRaw("courts.{$column} AS value, COUNT(*) AS courts, SUM(CASE WHEN courts.is_active THEN 1 ELSE 0 END) AS active")
            ->groupBy("courts.{$column}")->orderBy("courts.{$column}")->get();

        return ['level' => $level, 'items' => $rows->map(fn ($r) => [
            'value' => $r->value, 'courts' => (int) $r->courts, 'active' => (int) $r->active,
        ])->all()];
    }

    /** @return array<string, int> what refers to the court (counts only; never which case or whose) */
    public function usage(Court $court): array
    {
        $rooms = $court->courtrooms()->select('id');
        $name = mb_strtolower($court->name);

        return [
            'courtrooms' => $court->courtrooms()->count(),
            'cause_list_items' => CauseListItem::query()->whereIn('courtroom_id', $rooms)->count(),
            'board_updates' => CourtroomUpdate::query()->whereIn('courtroom_id', $court->courtrooms()->select('id'))->count(),
            // Cases and hearings name their court as text: the same name counts as a reference.
            'cases' => DB::table('cases')->whereRaw('LOWER(court_name) = ?', [$name])->count(),
            'hearings' => DB::table('hearings')->whereRaw('LOWER(court_name) = ?', [$name])->count(),
        ];
    }

    /** @param array<string, mixed> $data validated */
    public function create(User $by, array $data): Court
    {
        $key = Court::lookupKey((string) $data['name'], $data['city'] ?? null);
        if (Court::query()->where('lookup_key', $key)->exists()) {
            ApiAbort::with(__('courts.court_exists'), 'court_exists', 409);
        }
        $court = new Court;
        $court->forceFill([...$this->fields($data), 'lookup_key' => $key, 'created_by' => $by->id, 'source' => CourtDataSource::Manual->value, 'is_active' => true])->save();
        $this->audit->record('courts.master.created', 'courts', ['type' => 'court', 'uuid' => $court->uuid], null, $this->snapshot($court));

        return $court;
    }

    /** @param array<string, mixed> $data validated (partial) */
    public function update(Court $court, array $data): Court
    {
        $before = $this->snapshot($court);
        $basic = array_intersect_key($data, array_flip(['name', 'type', 'city', 'state']));
        if ($basic !== []) {
            $this->directory->updateCourt($court, $basic);
        }
        $extra = array_intersect_key($this->fields([...$court->only(self::CSV_COLUMNS), ...$data]), array_flip(['district', 'complex_name', 'establishment_code', 'address', 'pincode']));
        $court->forceFill(array_intersect_key($extra, $data))->save();
        $this->audit->record('courts.master.updated', 'courts', ['type' => 'court', 'uuid' => $court->uuid], $before, $this->snapshot($court));

        return $court;
    }

    public function setActive(Court $court, bool $active, ?string $reason): Court
    {
        $before = (bool) $court->is_active;
        $court->forceFill(['is_active' => $active])->save();
        $this->audit->record($active ? 'courts.master.activated' : 'courts.master.deactivated', 'courts', ['type' => 'court', 'uuid' => $court->uuid],
            ['is_active' => $before], ['is_active' => $active, 'name' => $court->name], $reason);

        return $court;
    }

    public function delete(Court $court, ?string $reason): void
    {
        $usage = $this->usage($court);
        if (array_sum($usage) > 0) {
            ApiAbort::with(__('admin_courts.errors.court_in_use'), 'court_in_use', 422, ['usage' => $usage]);
        }
        $snapshot = $this->snapshot($court);
        $uuid = $court->uuid;
        $court->delete();
        $this->audit->record('courts.master.deleted', 'courts', ['type' => 'court', 'uuid' => $uuid], $snapshot, null, $reason);
    }

    /**
     * Reads a CSV upload and classifies each row (new / duplicate / invalid) without writing a court.
     */
    public function preview(User $admin, UploadedFile $file): AdminImportPreview
    {
        $handle = fopen($file->getRealPath(), 'r');
        if ($handle === false) {
            ApiAbort::with(__('admin_courts.errors.csv_unreadable'), 'csv_unreadable', 422);
        }
        $header = fgetcsv($handle, 0, ',', '"', '');
        $header = is_array($header) ? array_map(fn ($h) => mb_strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header) : [];
        $missing = array_diff(['name', 'type'], $header);
        $unknown = array_diff(array_filter($header, fn ($h) => $h !== ''), self::CSV_COLUMNS);
        if ($header === [] || $missing !== [] || $unknown !== []) {
            fclose($handle);
            ApiAbort::with(__('admin_courts.errors.csv_header', ['columns' => implode(', ', self::CSV_COLUMNS)]), 'csv_header_invalid', 422,
                ['missing' => array_values($missing), 'unknown' => array_values($unknown)]);
        }

        $max = max(1, (int) config('legalworkspace.community_admin.courts_csv_max_rows', 2000));
        $rows = [];
        $writable = [];
        $seen = [];
        $line = 1;
        while (($cells = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            $line++;
            if ($cells === [null] || implode('', array_map(fn ($c) => trim((string) $c), $cells)) === '') {
                continue;
            }
            if (count($rows) >= $max) {
                fclose($handle);
                ApiAbort::with(__('admin_courts.errors.csv_too_many_rows', ['max' => $max]), 'csv_too_many_rows', 422);
            }
            $data = [];
            foreach ($header as $i => $column) {
                if ($column !== '') {
                    $data[$column] = trim((string) ($cells[$i] ?? ''));
                }
            }
            $rows[] = $this->classifyRow($line, $data, $seen, $writable);
        }
        fclose($handle);
        if ($rows === []) {
            ApiAbort::with(__('admin_courts.errors.csv_empty'), 'csv_empty', 422);
        }

        $counts = ['total' => count($rows), self::NEW => 0, self::DUPLICATE => 0, self::INVALID => 0];
        foreach ($rows as $row) {
            $counts[$row['outcome']]++;
        }
        $preview = AdminImportPreview::query()->create([
            'kind' => AdminImportPreview::KIND_COURTS,
            'admin_user_id' => $admin->id,
            'rows' => $writable,
            'summary' => ['counts' => $counts, 'rows' => $rows],
            'expires_at' => now()->addMinutes(max(1, (int) config('legalworkspace.community_admin.import_preview_minutes', 60))),
        ]);
        $this->audit->record('courts.import.previewed', 'courts', ['type' => 'import_preview', 'uuid' => $preview->uuid], null, $counts);

        return $preview;
    }

    /**
     * Adds the previewed new courts. A row that became a duplicate since the preview is skipped.
     *
     * @return array{created: int, skipped: int}
     */
    public function commit(User $admin, AdminImportPreview $preview): array
    {
        $result = DB::transaction(function () use ($admin, $preview) {
            $locked = AdminImportPreview::query()->whereKey($preview->id)->lockForUpdate()->first();
            if ($locked?->committed_at !== null) {
                ApiAbort::with(__('admin_legal.errors.preview_committed'), 'preview_committed', 409);
            }
            $created = 0;
            $skipped = 0;
            foreach ((array) $preview->rows as $data) {
                $key = Court::lookupKey((string) $data['name'], $data['city'] ?? null);
                if (Court::query()->where('lookup_key', $key)->exists()) {
                    $skipped++;

                    continue;
                }
                $court = new Court;
                $court->forceFill([...$this->fields($data), 'lookup_key' => $key, 'created_by' => $admin->id,
                    'source' => CourtDataSource::Manual->value, 'is_active' => true])->save();
                $created++;
            }
            $result = ['created' => $created, 'skipped' => $skipped];
            $preview->forceFill(['committed_at' => now(), 'result' => $result])->save();

            return $result;
        });
        $this->audit->record('courts.import.committed', 'courts', ['type' => 'import_preview', 'uuid' => $preview->uuid], null, $result);

        return $result;
    }

    /** @return array<string, mixed> validation rules of the master fields */
    public static function rules(bool $partial): array
    {
        $sometimes = $partial ? ['sometimes'] : [];
        $text = fn (int $max) => ['sometimes', 'nullable', 'string', 'max:'.$max, 'not_regex:/^[=+\-@\t\r]/'];

        return [
            'name' => [...$sometimes, 'required', 'string', 'min:3', 'max:200', 'not_regex:/^[=+\-@\t\r]/'],
            'type' => [...$sometimes, 'required', Rule::enum(CourtType::class)],
            'city' => $text(100),
            'state' => $text(100),
            'district' => $text(100),
            'complex_name' => $text(200),
            'establishment_code' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9][A-Za-z0-9\/._-]*$/'],
            'address' => $text(300),
            'pincode' => ['sometimes', 'nullable', 'string', 'regex:/^[1-9][0-9]{5}$/'],
        ];
    }

    /** @return array<string, mixed> */
    public function snapshot(Court $court): array
    {
        return [
            'name' => $court->name, 'type' => $court->type instanceof CourtType ? $court->type->value : $court->type,
            'state' => $court->state, 'district' => $court->district, 'city' => $court->city, 'complex_name' => $court->complex_name,
            'establishment_code' => $court->establishment_code, 'address' => $court->address, 'pincode' => $court->pincode,
            'is_active' => (bool) $court->is_active, 'source' => $court->source,
        ];
    }

    /**
     * @param  array<string, string>  $data
     * @param  array<string, int>  $seen  lookup key → line, for repeats in the file
     * @param  list<array<string, mixed>>  $writable
     * @return array<string, mixed>
     */
    private function classifyRow(int $line, array $data, array &$seen, array &$writable): array
    {
        $values = array_map(fn ($v) => $v === '' ? null : $v, $data);
        $validator = Validator::make($values, self::rules(false));
        $row = ['line' => $line, 'data' => array_intersect_key($data, array_flip(self::CSV_COLUMNS)), 'outcome' => self::INVALID, 'reasons' => []];
        if ($validator->fails()) {
            return [...$row, 'reasons' => array_values(array_unique($validator->errors()->all())), 'fields' => array_keys($validator->errors()->toArray())];
        }
        $key = Court::lookupKey((string) $values['name'], $values['city'] ?? null);
        if (isset($seen[$key])) {
            return [...$row, 'outcome' => self::DUPLICATE, 'reasons' => [__('admin_courts.preview.repeated_in_file', ['line' => $seen[$key]])], 'reason_codes' => ['repeated_in_file']];
        }
        $seen[$key] = $line;
        $existing = Court::query()->where('lookup_key', $key)->first();
        if ($existing !== null) {
            return [...$row, 'outcome' => self::DUPLICATE, 'reasons' => [__('admin_courts.preview.already_listed')], 'reason_codes' => ['already_listed'],
                'court' => ['uuid' => $existing->uuid, 'name' => $existing->name, 'is_active' => (bool) $existing->is_active]];
        }
        $writable[] = array_intersect_key($values, array_flip(self::CSV_COLUMNS));

        return [...$row, 'outcome' => self::NEW];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function fields(array $data): array
    {
        $text = fn (string $key): ?string => isset($data[$key]) ? (trim((string) $data[$key]) ?: null) : null;
        $type = $data['type'] ?? CourtType::Other;

        return [
            'name' => trim((string) ($data['name'] ?? '')),
            'type' => $type instanceof CourtType ? $type->value : (string) $type,
            'city' => $text('city'),
            'state' => $text('state'),
            'district' => $text('district'),
            'complex_name' => $text('complex_name'),
            'establishment_code' => ($code = $text('establishment_code')) !== null ? mb_strtoupper($code) : null,
            'address' => $text('address'),
            'pincode' => $text('pincode'),
        ];
    }
}
