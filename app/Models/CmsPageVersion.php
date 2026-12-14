<?php

namespace App\Models;

use App\Enums\CmsPageKey;
use App\Enums\CmsPageStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of a CMS page (Phase 16, D10). Changed only through App\Services\Cms\CmsPages; versions are never deleted.
 */
class CmsPageVersion extends Model
{
    use HasUuids;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected $guarded = ['id'];

    protected $hidden = ['id', 'created_by', 'updated_by', 'published_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'page_key' => CmsPageKey::class,
            'status' => CmsPageStatus::class,
            'version' => 'integer',
            'based_on_version' => 'integer',
            'published_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** @return BelongsTo<User, $this> */
    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }
}
