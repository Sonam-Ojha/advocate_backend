<?php

namespace App\Services\Courts;

use App\Enums\CourtDataSource;
use App\Enums\CourtType;
use App\Models\Court;
use App\Models\Courtroom;
use App\Models\User;
use App\Support\Api\ApiAbort;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;

/**
 * The shared court directory (Phase 12): courts and their court rooms, the
 * same list for every advocate. It is never seeded: advocates add the courts
 * they appear in and the Super Admin tidies the list (rename, deactivate).
 * The same name written slightly differently finds the existing row.
 */
class CourtDirectory
{
    /** @return Builder<Court> */
    public function courts(string $q = '', ?CourtType $type = null, bool $withInactive = false): Builder
    {
        return Court::query()
            ->when(! $withInactive, fn (Builder $query) => $query->where('courts.is_active', true))
            ->when($type, fn (Builder $query) => $query->where('courts.type', $type->value))
            ->when($q !== '', fn (Builder $query) => $query->where(fn (Builder $w) => Like::any($w, ['courts.name', 'courts.city', 'courts.state'], $q)))
            ->orderBy('courts.name')
            ->orderBy('courts.id');
    }

    public function findCourt(string $uuid, bool $withInactive = false): Court
    {
        return Court::query()
            ->when(! $withInactive, fn (Builder $query) => $query->where('is_active', true))
            ->where('uuid', $uuid)
            ->firstOrFail();
    }

    public function findCourtroom(string $uuid, bool $withInactive = false): Courtroom
    {
        return Courtroom::query()
            ->with('court')
            ->when(! $withInactive, fn (Builder $query) => $query->where('courtrooms.is_active', true)
                ->whereHas('court', fn (Builder $court) => $court->where('courts.is_active', true)))
            ->where('courtrooms.uuid', $uuid)
            ->firstOrFail();
    }

    /**
     * Adds a court, or returns the one already listed under the same name and city.
     *
     * @param  array<string, mixed>  $data
     * @param  CourtDataSource  $source  Phase 16: `community` when an advocate adds the court, `manual` when an admin does
     * @return array{0: Court, 1: bool} the court and whether it was created now
     */
    public function addCourt(array $data, User $actor, CourtDataSource $source = CourtDataSource::Community): array
    {
        $key = Court::lookupKey((string) $data['name'], $data['city'] ?? null);
        $existing = Court::query()->where('lookup_key', $key)->first();
        if ($existing !== null) {
            if (! $existing->is_active) {
                ApiAbort::with(__('courts.court_inactive'), 'court_inactive', 409);
            }

            return [$existing, false];
        }

        $court = new Court;
        $court->fill($this->courtFields($data));
        $court->lookup_key = $key;
        $court->created_by = $actor->id;
        $court->source = $source->value;
        $court->save();

        return [$court, true];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: Courtroom, 1: bool}
     */
    public function addCourtroom(Court $court, array $data, User $actor): array
    {
        $key = Courtroom::lookupKey((string) $data['name']);
        $existing = $court->courtrooms()->where('lookup_key', $key)->first();
        if ($existing !== null) {
            if (! $existing->is_active) {
                ApiAbort::with(__('courts.courtroom_inactive'), 'courtroom_inactive', 409);
            }

            return [$existing->setRelation('court', $court), false];
        }

        $room = new Courtroom;
        $room->court_id = $court->id;
        $room->name = trim((string) $data['name']);
        $room->judge_name = isset($data['judge_name']) ? (trim((string) $data['judge_name']) ?: null) : null;
        $room->lookup_key = $key;
        $room->created_by = $actor->id;
        $room->save();

        return [$room->setRelation('court', $court), true];
    }

    /** @param  array<string, mixed>  $data */
    public function updateCourt(Court $court, array $data): Court
    {
        $court->fill(array_intersect_key($this->courtFields([...$court->only(['name', 'type', 'city', 'state']), ...$data]), $data));
        if (array_key_exists('is_active', $data)) {
            $court->is_active = (bool) $data['is_active'];
        }
        $key = Court::lookupKey((string) $court->name, $court->city);
        if ($key !== $court->lookup_key && Court::query()->where('lookup_key', $key)->whereKeyNot($court->id)->exists()) {
            ApiAbort::with(__('courts.court_exists'), 'court_exists', 409);
        }
        $court->lookup_key = $key;
        $court->save();

        return $court;
    }

    /** @param  array<string, mixed>  $data */
    public function updateCourtroom(Courtroom $room, array $data): Courtroom
    {
        if (array_key_exists('name', $data)) {
            $room->name = trim((string) $data['name']);
        }
        if (array_key_exists('judge_name', $data)) {
            $room->judge_name = trim((string) $data['judge_name']) ?: null;
        }
        if (array_key_exists('is_active', $data)) {
            $room->is_active = (bool) $data['is_active'];
        }
        $key = Courtroom::lookupKey((string) $room->name);
        if ($key !== $room->lookup_key && Courtroom::query()->where('court_id', $room->court_id)->where('lookup_key', $key)->whereKeyNot($room->id)->exists()) {
            ApiAbort::with(__('courts.courtroom_exists'), 'courtroom_exists', 409);
        }
        $room->lookup_key = $key;
        $room->save();

        return $room;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function courtFields(array $data): array
    {
        $text = fn (string $key): ?string => isset($data[$key]) ? (trim((string) $data[$key]) ?: null) : null;
        $type = $data['type'] ?? CourtType::Other;

        return [
            'name' => trim((string) ($data['name'] ?? '')),
            'type' => $type instanceof CourtType ? $type->value : (string) $type,
            'city' => $text('city'),
            'state' => $text('state'),
        ];
    }
}
