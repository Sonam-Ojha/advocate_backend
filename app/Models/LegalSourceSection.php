<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One section / article of an act in the legal reference library (Phase 10). */
#[Fillable(['legal_source_id', 'number', 'number_key', 'heading', 'text', 'position', 'status', 'effective_from', 'note'])]
class LegalSourceSection extends Model
{
    public const STATUS_IN_FORCE = 'in_force';

    public const STATUS_OMITTED = 'omitted';

    public const STATUS_REPEALED = 'repealed';

    public const STATUSES = [self::STATUS_IN_FORCE, self::STATUS_OMITTED, self::STATUS_REPEALED];

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['effective_from' => 'date', 'position' => 'integer'];
    }

    /** @return BelongsTo<LegalSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(LegalSource::class, 'legal_source_id');
    }

    /** "438(1)" → "438", "21A" → "21a", "Article 21" → "21". */
    public static function key(string $number): string
    {
        $number = mb_strtolower(trim($number));
        $number = (string) preg_replace('/^(section|sec\.?|s\.|article|art\.?|धारा|अनुच्छेद)\s*/u', '', $number);

        return preg_match('/^(\d+[a-z]{0,2})/u', $number, $m) ? $m[1] : mb_substr($number, 0, 20);
    }
}
