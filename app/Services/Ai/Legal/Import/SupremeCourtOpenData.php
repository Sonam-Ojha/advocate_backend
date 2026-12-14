<?php

namespace App\Services\Ai\Legal\Import;

use App\Models\LegalSource;

/**
 * Supreme Court of India judgments from the "Indian Supreme Court Judgments"
 * open dataset (AWS Open Data Registry, CC-BY-4.0; scraped from the Court's
 * e-SCR portal, scr.sci.gov.in). Free, no account. One judgment = a PDF
 * (`data/pdf/year=Y/english/<path>_EN.pdf`) and a metadata record
 * (`metadata/json/year=Y/<path>.json`).
 */
class SupremeCourtOpenData extends OpenDataJudgments
{
    public const COURT = 'Supreme Court of India';

    public const ATTRIBUTION = 'Supreme Court of India, e-SCR (scr.sci.gov.in), via the Indian Supreme Court Judgments open dataset (AWS Open Data, CC-BY-4.0).';

    public function type(): string
    {
        return LegalSource::ORIGIN_SUPREME_COURT;
    }

    protected function bucketName(): string
    {
        return (string) config('legalworkspace.ai.library.open_data.supreme_court_bucket');
    }

    public function rules(): array
    {
        return [
            'year' => ['required', 'integer', 'between:1950,'.now()->year],
            'limit' => ['required', 'integer', 'between:1,'.(int) config('legalworkspace.ai.library.open_data.max_per_run', 100)],
            'offset' => ['nullable', 'integer', 'between:0,100000'],
        ];
    }

    public function candidates(array $params): array
    {
        $year = (int) $params['year'];
        $offset = (int) ($params['offset'] ?? 0);
        $seen = 0;
        $objects = $this->bucket->objects($this->bucketName(), "data/pdf/year={$year}/english/", (int) $params['limit'], function (array $object) use (&$seen, $offset) {
            return str_ends_with($object['key'], '_EN.pdf') && $seen++ >= $offset;
        });

        return array_map(fn (array $o) => [
            'id' => $year.'/'.substr(basename($o['key']), 0, -strlen('_EN.pdf')),
            'key' => $o['key'],
            'size' => $o['size'],
            'etag' => $o['etag'],
        ], $objects);
    }

    public function locate(string $externalId): array
    {
        [$year, $path] = array_pad(explode('/', $externalId, 2), 2, '');
        if (! ctype_digit($year) || ! preg_match('/^[A-Za-z0-9_\-]+$/', $path)) {
            throw new LegalImportException(LegalImportException::INVALID);
        }

        return [
            'candidate' => ['id' => $externalId, 'key' => "data/pdf/year={$year}/english/{$path}_EN.pdf", 'size' => 0, 'etag' => null],
            'params' => ['year' => (int) $year],
        ];
    }

    public function remoteVersion(string $externalId): ?string
    {
        return $this->bucket->version($this->bucketName(), $this->locate($externalId)['candidate']['key']);
    }

    public function fetch(array $candidate, array $params): array
    {
        [$year, $path] = explode('/', $candidate['id'], 2);
        $record = $this->metadata("metadata/json/year={$year}/{$path}.json");
        $html = $record['raw_html'];

        $title = preg_match('/aria-label="\s*(.*?)\s*pdf\s*"/isu', $html, $m) ? self::plain($m[1]) : null;
        if ($title === null) {
            throw new LegalImportException(LegalImportException::METADATA_INVALID);
        }
        $title = self::parties($title);

        $citations = [];
        if (preg_match('/class=[\'"]ncDisplay[\'"]>(.*?)<\/span>/isu', $html, $m) && ($nc = self::plain($m[1])) !== null) {
            $citations[] = $nc;
        } elseif (preg_match('/^(\d{4})INSC(\d+)$/', (string) ($record['nc_display'] ?? ''), $m)) {
            $citations[] = "{$m[1]} INSC {$m[2]}";
        }
        if (preg_match('/class=[\'"]escrText[\'"]>(.*?)<\/span>/isu', $html, $m) && ($scr = self::plain($m[1])) !== null) {
            $citations[] = $scr;
        }
        if ($citations === []) {
            throw new LegalImportException(LegalImportException::METADATA_INVALID);
        }

        $bench = preg_match('/<strong>\s*Coram\s*:(.*?)<\/strong>/isu', $html, $m) ? self::plain(preg_replace('/<sup.*?<\/sup>/isu', '', $m[1])) : null;
        $headnote = preg_match('/Coram\s*:.*?<\/strong>\s*<br>(.*?)<br>\s*<strong class=[\'"]caseDetailsTD/isu', $html, $m) ? self::plain($m[1]) : null;
        $decided = self::date(self::detail($html, 'Decision Date'));
        $caseNumber = self::detail($html, 'Case No');

        $pdf = $this->pdfText($candidate['key']);
        $this->text->assertMatches($pdf['text'], array_filter([$citations[0], $caseNumber]), $title);
        if ($decided !== null && ! JudgmentText::mentionsDate($pdf['text'], $decided)) {
            $decided = null; // not confirmed by the judgment itself: left empty rather than guessed
        }

        return [
            'kind' => LegalSource::KIND_JUDGMENT,
            'title' => $title,
            'citations' => $citations,
            'court' => self::COURT,
            'decided_on' => $decided,
            'year' => $decided !== null ? (int) substr($decided, 0, 4) : (int) $year,
            'case_number' => $caseNumber !== null ? mb_substr($caseNumber, 0, 200) : null,
            'bench' => $bench !== null ? mb_substr($bench, 0, 500) : null,
            'summary' => $headnote !== null ? mb_substr($headnote, 0, 20000) : null,
            'body' => $pdf['text'],
            'source_url' => $this->bucket->url($this->bucketName(), $candidate['key']),
            'text_status' => LegalSource::TEXT_IMPORTED,
            'origin' => $this->type(),
            'external_id' => $candidate['id'],
            'remote_version' => $pdf['etag'] ?? $candidate['etag'],
            'license' => self::LICENSE,
            'attribution' => self::ATTRIBUTION,
        ];
    }
}
