<?php

namespace App\Services\Search\Providers;

use App\Enums\Permission;
use App\Models\LegalSource;
use App\Services\Preferences\Capabilities;
use App\Services\Search\BaseProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** The legal reference library (GET /ai/library: advocates with the AI assistant permission). */
class LibrarySearch extends BaseProvider
{
    public function type(): string
    {
        return 'library';
    }

    public function available(Capabilities $can): bool
    {
        return $can->feature('ai_assistant') && $can->hasPermission(Permission::UseAiAssistant);
    }

    public function query(Capabilities $can, string $term): Builder
    {
        return LegalSource::query()
            ->published()
            ->where(fn (Builder $w) => $this->orLike($w, [
                'legal_sources.title', 'legal_sources.short_name', 'legal_sources.citations',
                'legal_sources.case_number', 'legal_sources.court',
            ], $term))
            ->orderBy('legal_sources.kind')
            ->orderBy('legal_sources.title')
            ->orderBy('legal_sources.id');
    }

    public function item(Model $row, Capabilities $can): array
    {
        /** @var LegalSource $row */
        return $this->make($row->uuid, (string) $row->title, $row->short_name ?: $row->case_number, [
            'kind' => $row->kind,
            'court' => $row->court,
            'year' => $row->year,
            'text_status' => $row->text_status,
            'status' => $row->status,
        ], ['type' => 'library', 'source' => $row->uuid]);
    }
}
