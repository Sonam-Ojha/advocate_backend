<?php

namespace App\Services\Ai\Legal\Import;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Anonymous, read-only access to a public open-data bucket (AWS Open Data
 * Registry): list keys and fetch objects over plain HTTPS. No account, no key,
 * no cost. Only the host pattern configured for the dataset is ever called.
 */
class OpenDataBucket
{
    public function url(string $bucket, string $key = ''): string
    {
        $base = str_replace('{bucket}', $bucket, (string) config('legalworkspace.ai.library.open_data.endpoint'));

        // "year=2024" stays readable: "=" is allowed in a path segment.
        $path = implode('/', array_map(fn (string $part) => str_replace('%3D', '=', rawurlencode($part)), explode('/', ltrim($key, '/'))));

        return rtrim($base, '/').'/'.$path;
    }

    /**
     * One page of a listing.
     *
     * @return array{objects: list<array{key: string, size: int, etag: ?string}>, prefixes: list<string>, next: ?string}
     */
    public function list(string $bucket, string $prefix, bool $delimited = false, int $max = 1000, ?string $after = null): array
    {
        $query = ['list-type' => 2, 'prefix' => $prefix, 'max-keys' => max(1, min(1000, $max))];
        if ($delimited) {
            $query['delimiter'] = '/';
        }
        if ($after !== null) {
            $query['continuation-token'] = $after;
        }
        $response = $this->send(fn () => $this->client()->get($this->url($bucket), $query));
        if ($response->failed()) {
            throw new LegalImportException(LegalImportException::SOURCE_UNREACHABLE, 'listing HTTP '.$response->status());
        }

        $xml = @simplexml_load_string($response->body());
        if ($xml === false) {
            throw new LegalImportException(LegalImportException::SOURCE_UNREACHABLE, 'listing is not XML');
        }
        $objects = [];
        foreach ($xml->Contents as $item) {
            $objects[] = ['key' => (string) $item->Key, 'size' => (int) $item->Size, 'etag' => trim((string) $item->ETag, '"') ?: null];
        }
        $prefixes = [];
        foreach ($xml->CommonPrefixes as $item) {
            $prefixes[] = (string) $item->Prefix;
        }

        return [
            'objects' => $objects,
            'prefixes' => $prefixes,
            'next' => (string) $xml->IsTruncated === 'true' ? ((string) $xml->NextContinuationToken ?: null) : null,
        ];
    }

    /**
     * Objects under a prefix, in key order, until `$limit` of them pass `$accept`.
     *
     * @param  callable(array{key: string, size: int, etag: ?string}): bool  $accept
     * @return list<array{key: string, size: int, etag: ?string}>
     */
    public function objects(string $bucket, string $prefix, int $limit, callable $accept, int $maxPages = 30): array
    {
        $found = [];
        $after = null;
        for ($page = 0; $page < $maxPages; $page++) {
            $listing = $this->list($bucket, $prefix, false, 1000, $after);
            foreach ($listing['objects'] as $object) {
                if ($accept($object)) {
                    $found[] = $object;
                    if (count($found) >= $limit) {
                        return $found;
                    }
                }
            }
            $after = $listing['next'];
            if ($after === null) {
                break;
            }
        }

        return $found;
    }

    /** @return array{body: string, etag: ?string}|null null when the object does not exist */
    public function get(string $bucket, string $key, int $maxBytes): ?array
    {
        $response = $this->send(fn () => $this->client()->get($this->url($bucket, $key)));
        if ($response->status() === 404 || $response->status() === 403) {
            return null;
        }
        if ($response->failed()) {
            throw new LegalImportException(LegalImportException::SOURCE_UNREACHABLE, 'object HTTP '.$response->status());
        }
        $body = $response->body();
        if (strlen($body) > $maxBytes) {
            throw new LegalImportException(LegalImportException::INVALID, 'object larger than the configured limit');
        }

        return ['body' => $body, 'etag' => trim((string) $response->header('ETag'), '"') ?: null];
    }

    /** The object's current version marker (ETag), or null when it is gone. */
    public function version(string $bucket, string $key): ?string
    {
        $response = $this->send(fn () => $this->client()->head($this->url($bucket, $key)));
        if ($response->failed()) {
            if (in_array($response->status(), [403, 404], true)) {
                return null;
            }
            throw new LegalImportException(LegalImportException::SOURCE_UNREACHABLE, 'head HTTP '.$response->status());
        }

        return trim((string) $response->header('ETag'), '"') ?: null;
    }

    private function client(): PendingRequest
    {
        return Http::connectTimeout(10)->timeout((int) config('legalworkspace.ai.library.open_data.timeout_seconds', 60))
            ->withUserAgent('LegalLibraryImporter/1.0')->retry(2, 500, throw: false);
    }

    /** @param  callable(): Response  $call */
    private function send(callable $call): Response
    {
        try {
            return $call();
        } catch (ConnectionException $e) {
            throw new LegalImportException(LegalImportException::SOURCE_UNREACHABLE, 'connection failed');
        }
    }
}
