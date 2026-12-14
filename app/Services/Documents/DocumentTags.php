<?php

namespace App\Services\Documents;

use App\Models\Document;
use App\Models\DocumentTag;

/**
 * Practice-wide tags. Names are trimmed, inner spaces collapsed and matched
 * case-insensitively, so "Evidence" and "evidence" are one tag.
 */
class DocumentTags
{
    public const MAX_PER_DOCUMENT = 10;

    public const MAX_LENGTH = 40;

    /**
     * @param  array<int, string>  $names
     * @return array<int, string> the tag names now on the document
     */
    public function sync(Document $document, array $names): array
    {
        $clean = [];
        foreach ($names as $name) {
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));
            if ($name === '') {
                continue;
            }
            $clean[mb_strtolower($name)] = mb_substr($name, 0, self::MAX_LENGTH);
        }
        $clean = array_slice($clean, 0, self::MAX_PER_DOCUMENT, true);

        $ids = [];
        foreach ($clean as $lower => $name) {
            $tag = DocumentTag::query()
                ->where('organization_id', $document->organization_id)
                ->whereRaw('LOWER(name) = ?', [$lower])
                ->first()
                ?? DocumentTag::create(['organization_id' => $document->organization_id, 'name' => $name]);
            $ids[] = $tag->id;
        }

        $document->tags()->sync($ids);

        return $document->tags()->pluck('name')->all();
    }
}
