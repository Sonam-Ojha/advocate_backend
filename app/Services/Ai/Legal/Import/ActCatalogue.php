<?php

namespace App\Services\Ai\Legal\Import;

use App\Models\LegalSource;

/**
 * The catalogue of central acts shipped with the product
 * (`resources/legal-catalogue/central-acts.json`): for each act its official
 * page and the facts read from it (number, dates, whether it is repealed and
 * by what). It holds no act text — the official portal's terms do not allow
 * its text to be copied without written permission — so every entry is
 * imported as `link_only` and can never verify a citation. Nothing is added
 * to the library until a Super Admin asks for it.
 */
class ActCatalogue
{
    /** @return array{name: string, note: string, verified_on: ?string, attribution: ?string, acts: list<array<string, mixed>>} */
    public function read(): array
    {
        $data = json_decode((string) file_get_contents(resource_path('legal-catalogue/central-acts.json')), true);
        if (! is_array($data) || ! is_array($data['acts'] ?? null)) {
            throw new LegalImportException(LegalImportException::INVALID, 'catalogue file');
        }

        return [
            'name' => (string) ($data['name'] ?? ''),
            'note' => (string) ($data['note'] ?? ''),
            'verified_on' => $data['verified_on'] ?? null,
            'attribution' => $data['attribution'] ?? null,
            'acts' => array_values($data['acts']),
        ];
    }

    /** @return list<array<string, mixed>> source payloads for LegalLibraryImporter */
    public function sources(): array
    {
        $catalogue = $this->read();

        return array_map(fn (array $act) => [
            'kind' => LegalSource::KIND_ACT,
            'title' => $act['title'],
            'short_name' => $act['short_name'] ?? null,
            'aliases' => $act['aliases'] ?? [],
            'year' => $act['year'] ?? null,
            'act_number' => $act['act_number'] ?? null,
            'enacted_on' => $act['enacted_on'] ?? null,
            'commenced_on' => $act['commenced_on'] ?? null,
            'status' => $act['status'] ?? null,
            'repealed_on' => $act['repealed_on'] ?? null,
            'repealed_by' => $act['repealed_by'] ?? null,
            'status_note' => $act['status_note'] ?? null,
            'source_url' => $act['source_url'],
            'text_status' => LegalSource::TEXT_LINK_ONLY,
            'origin' => LegalSource::ORIGIN_CATALOGUE,
            'external_id' => $act['id'],
            'attribution' => $catalogue['attribution'],
            'fetched_at' => $catalogue['verified_on'] !== null ? $catalogue['verified_on'].' 00:00:00' : null,
        ], $catalogue['acts']);
    }
}
