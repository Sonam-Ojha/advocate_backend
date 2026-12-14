<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An act or judgment of the legal reference library (Phase 10). Imported by a
 * Super Admin from an official or openly licensed source (`source_url`);
 * nothing is pre-loaded. AI citations count as verified only when they match
 * an entry whose text was really imported (`text_status` = imported) or a
 * case document. A `link_only` entry is an official link without text: it
 * can tell the user where to read the law and whether it is repealed, but it
 * never verifies a citation.
 */
#[Fillable([
    'kind', 'title', 'short_name', 'aliases', 'citations', 'court', 'decided_on', 'year', 'source_url', 'summary', 'created_by',
    'text_status', 'origin', 'external_id', 'remote_version', 'act_number', 'enacted_on', 'commenced_on', 'status', 'repealed_on',
    'repealed_by', 'status_note', 'case_number', 'bench', 'body', 'license', 'attribution', 'checksum', 'version', 'fetched_at',
    'verified_at', 'indexed_at', 'title_hi', 'summary_hi', 'category',
])]
#[Hidden(['id', 'created_by', 'published_by'])]
class LegalSource extends Model
{
    use HasUuids;

    public const KIND_ACT = 'act';

    public const KIND_JUDGMENT = 'judgment';

    public const KINDS = [self::KIND_ACT, self::KIND_JUDGMENT];

    public const TEXT_IMPORTED = 'imported';

    public const TEXT_LINK_ONLY = 'link_only';

    public const TEXT_STATUSES = [self::TEXT_IMPORTED, self::TEXT_LINK_ONLY];

    public const STATUS_IN_FORCE = 'in_force';

    public const STATUS_REPEALED = 'repealed';

    public const STATUSES = [self::STATUS_IN_FORCE, self::STATUS_REPEALED];

    public const ORIGIN_MANUAL = 'manual';

    public const ORIGIN_CATALOGUE = 'catalogue';

    public const ORIGIN_SUPREME_COURT = 'sc_open_data';

    public const ORIGIN_HIGH_COURT = 'hc_open_data';

    public const ORIGINS = [self::ORIGIN_MANUAL, self::ORIGIN_CATALOGUE, self::ORIGIN_SUPREME_COURT, self::ORIGIN_HIGH_COURT];

    /**
     * Publication workflow (Phase 16, D8): only published entries are used for answers, retrieval, citation checks and the
     * provision guard, and only they are shown to advocates. Drafts wait for an admin with `legal.approve`; archived entries
     * are hidden, never deleted.
     */
    public const PUBLICATION_DRAFT = 'draft';

    public const PUBLICATION_PUBLISHED = 'published';

    public const PUBLICATION_ARCHIVED = 'archived';

    public const PUBLICATIONS = [self::PUBLICATION_DRAFT, self::PUBLICATION_PUBLISHED, self::PUBLICATION_ARCHIVED];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'aliases' => 'array',
            'citations' => 'array',
            'decided_on' => 'date',
            'enacted_on' => 'date',
            'commenced_on' => 'date',
            'repealed_on' => 'date',
            'year' => 'integer',
            'version' => 'integer',
            'fetched_at' => 'datetime',
            'verified_at' => 'datetime',
            'indexed_at' => 'datetime',
            'published_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<LegalSource>  $query
     * @return Builder<LegalSource>
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('publication_status'), self::PUBLICATION_PUBLISHED);
    }

    public function isPublished(): bool
    {
        return $this->publication_status === self::PUBLICATION_PUBLISHED;
    }

    /** Whether the entry holds text a citation can be checked against. */
    public function hasText(): bool
    {
        return $this->text_status === self::TEXT_IMPORTED;
    }

    public function isRepealed(): bool
    {
        return $this->status === self::STATUS_REPEALED;
    }

    /** @return HasMany<LegalSourceSection, $this> */
    public function sections(): HasMany
    {
        return $this->hasMany(LegalSourceSection::class)->orderBy('position');
    }

    /** @return HasMany<LegalSourceAmendment, $this> */
    public function amendments(): HasMany
    {
        return $this->hasMany(LegalSourceAmendment::class)->orderBy('position');
    }

    /** @return HasMany<LegalSourceChunk, $this> */
    public function chunks(): HasMany
    {
        return $this->hasMany(LegalSourceChunk::class)->orderBy('position');
    }
}
