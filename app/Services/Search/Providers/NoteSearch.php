<?php

namespace App\Services\Search\Providers;

use App\Models\CaseNote;
use App\Services\Practice\PracticeAccess;
use App\Services\Preferences\Capabilities;
use App\Services\Search\BaseProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Case notes on the cases the advocate can open (PracticeAccess; the notes tab shows them all). Advocates only. */
class NoteSearch extends BaseProvider
{
    public const EXCERPT = 120;

    public function __construct(private readonly PracticeAccess $practice) {}

    public function type(): string
    {
        return 'notes';
    }

    public function available(Capabilities $can): bool
    {
        return $can->practice !== null;
    }

    public function query(Capabilities $can, string $term): Builder
    {
        return CaseNote::query()
            ->whereIn('case_notes.case_id', $this->practice->cases($can->practice)->select('cases.id'))
            ->where(fn (Builder $w) => $this->orLike($w, ['case_notes.body'], $term))
            ->with(['legalCase', 'author'])
            ->orderByDesc('case_notes.created_at')
            ->orderByDesc('case_notes.id');
    }

    public function item(Model $row, Capabilities $can): array
    {
        /** @var CaseNote $row */
        $case = $row->legalCase;
        $excerpt = Str::limit((string) preg_replace('/\s+/u', ' ', (string) $row->body), self::EXCERPT);

        return $this->make($row->uuid, (string) ($case?->title ?? ''), $excerpt, [
            'visibility' => $row->visibility?->value,
            'author' => $row->author?->name,
            'created_at' => $row->created_at?->toIso8601String(),
            'case' => $case ? ['uuid' => $case->uuid, 'title' => $case->title] : null,
        ], ['type' => 'note', 'note' => $row->uuid, ...($case ? ['case' => $case->uuid] : [])]);
    }
}
