<?php

namespace App\Services\Search\Providers;

use App\Models\Document;
use App\Services\Documents\DocumentAccess;
use App\Services\Preferences\Capabilities;
use App\Services\Search\BaseProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Documents (DocumentAccess). Advocates: cases they can open; restricted documents only for their
 * uploader and members with documents.restricted; title and description. Clients: only documents
 * shared with them on their linked cases (never restricted or archived); title only.
 */
class DocumentSearch extends BaseProvider
{
    public function __construct(private readonly DocumentAccess $documents) {}

    public function type(): string
    {
        return 'documents';
    }

    public function roles(): array
    {
        return [Capabilities::ADVOCATE, Capabilities::CLIENT];
    }

    public function available(Capabilities $can): bool
    {
        return $can->isClient() || $can->practice !== null;
    }

    public function query(Capabilities $can, string $term): Builder
    {
        $client = $can->isClient();
        $base = $client ? $this->documents->forClient($can->user) : $this->documents->documents($can->practice);

        return $base
            ->with(['legalCase', 'currentVersion'])
            ->where(fn (Builder $w) => $this->orLike($w, $client ? ['documents.title'] : ['documents.title', 'documents.description'], $term))
            ->orderByRaw('CASE WHEN documents.archived_at IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('documents.updated_at')
            ->orderByDesc('documents.id');
    }

    public function item(Model $row, Capabilities $can): array
    {
        /** @var Document $row */
        $case = $row->legalCase;
        $meta = [
            'category' => $row->category->value,
            'extension' => $row->currentVersion?->extension,
            'case' => $case ? ['uuid' => $case->uuid, 'title' => $case->title] : null,
        ];
        if (! $can->isClient()) {
            $meta['archived'] = $row->archived_at !== null;
        }

        return $this->make($row->uuid, (string) $row->title, $case?->title, $meta, ['type' => 'document', 'document' => $row->uuid]);
    }
}
