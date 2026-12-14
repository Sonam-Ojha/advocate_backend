<?php

namespace App\Models;

use App\Enums\VerificationDocumentKind;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file attached to a verification request (Phase 16, D6), stored on the private `verification` disk and streamed only after
 * the access check (the advocate who uploaded it, or an admin with `verification.view`). Never return `disk` or `path`.
 */
class AdvocateVerificationDocument extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['id', 'request_id', 'user_id', 'disk', 'path'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['kind' => VerificationDocumentKind::class, 'size_bytes' => 'integer'];
    }

    /** @return BelongsTo<AdvocateVerificationRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(AdvocateVerificationRequest::class, 'request_id');
    }
}
