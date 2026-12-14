<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An internal admin note about an account (Phase 16). Never shown to the account holder. */
class AccountAdminNote extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['id', 'user_id', 'author_id'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
