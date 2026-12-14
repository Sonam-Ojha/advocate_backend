<?php

namespace App\Services\Ai\Legal\Import;

/**
 * A place judgments can be imported from. An adapter lists what it would
 * import for the given parameters and turns one listed item into the payload
 * LegalLibraryImporter stores. It never writes to the database itself.
 */
interface JudgmentSource
{
    /** The run type and the `origin` of the entries it produces. */
    public function type(): string;

    /**
     * Validation rules of the run parameters.
     *
     * @return array<string, mixed>
     */
    public function rules(): array;

    /**
     * Items the run would import, in a stable order.
     *
     * @param  array<string, mixed>  $params
     * @return list<array{id: string, key: string, size: int, etag: ?string}>
     */
    public function candidates(array $params): array;

    /**
     * Fetches one item, extracts and verifies its text.
     *
     * @param  array{id: string, key: string, size: int, etag: ?string}  $candidate
     * @param  array<string, mixed>  $params
     * @return array<string, mixed> a source payload for LegalLibraryImporter
     *
     * @throws LegalImportException
     */
    public function fetch(array $candidate, array $params): array;

    /**
     * The current version marker of an imported entry at the origin, or null
     * when it no longer exists there.
     */
    public function remoteVersion(string $externalId): ?string;

    /**
     * The candidate an imported entry was made from, for re-importing it.
     *
     * @return array{candidate: array{id: string, key: string, size: int, etag: ?string}, params: array<string, mixed>}
     */
    public function locate(string $externalId): array;
}
