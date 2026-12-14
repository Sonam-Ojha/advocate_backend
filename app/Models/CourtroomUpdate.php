<?php

namespace App\Models;

use App\Enums\CourtDataSource;
use App\Enums\CourtroomStatus;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One report to the live court room board (Phase 12): what the room is doing
 * and, when an item is being heard, its number or case reference. Reports are
 * never edited; the newest one of a room and day is its current state.
 */
#[Hidden(['id', 'courtroom_id', 'reported_by'])]
class CourtroomUpdate extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'board_date' => 'date',
            'status' => CourtroomStatus::class,
            'item_number' => 'integer',
            'source' => CourtDataSource::class,
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Courtroom, $this> */
    public function courtroom(): BelongsTo
    {
        return $this->belongsTo(Courtroom::class);
    }

    /** @return BelongsTo<User, $this> */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }
}
