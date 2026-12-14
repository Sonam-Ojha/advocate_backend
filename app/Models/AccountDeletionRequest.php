<?php

namespace App\Models;

use App\Enums\DeletionRequestStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A request by an advocate or client to delete their account (Phase 16). Approval deactivates the account; no data is erased
 * (erasure needs an owner data-retention policy). Changed only through App\Services\People\AccountDeletions.
 */
class AccountDeletionRequest extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['id', 'user_id', 'decided_by'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => DeletionRequestStatus::class,
            'decided_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
