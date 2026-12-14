<?php

namespace App\Services\Ai\Legal\Import;

use App\Models\LegalSource;
use Illuminate\Validation\Rule;

/**
 * High Court judgments from the "Indian High Court Judgments" open dataset
 * (AWS Open Data Registry, CC-BY-4.0; scraped from the eCourts judgments
 * portal, judgments.ecourts.gov.in). Free, no account. One judgment = a PDF
 * (`data/pdf/year=Y/court=C/bench=B/<name>.pdf`) and a metadata record
 * (`metadata/json/…/<name>.json`). Many entries are short orders; `min_size_kb`
 * lets the administrator skip them.
 */
class HighCourtOpenData extends OpenDataJudgments
{
    /** Court codes of the dataset (state_court) and the courts' names, as the dataset documents them. */
    public const COURTS = [
        '9_13' => 'Allahabad High Court',
        '27_1' => 'Bombay High Court',
        '19_16' => 'Calcutta High Court',
        '18_6' => 'Gauhati High Court',
        '36_29' => 'High Court for State of Telangana',
        '28_2' => 'High Court of Andhra Pradesh',
        '22_18' => 'High Court of Chhattisgarh',
        '7_26' => 'High Court of Delhi',
        '24_17' => 'High Court of Gujarat',
        '2_5' => 'High Court of Himachal Pradesh',
        '1_12' => 'High Court of Jammu and Kashmir',
        '20_7' => 'High Court of Jharkhand',
        '29_3' => 'High Court of Karnataka',
        '32_4' => 'High Court of Kerala',
        '23_23' => 'High Court of Madhya Pradesh',
        '14_25' => 'High Court of Manipur',
        '17_21' => 'High Court of Meghalaya',
        '21_11' => 'High Court of Orissa',
        '3_22' => 'High Court of Punjab and Haryana',
        '8_9' => 'High Court of Rajasthan',
        '11_24' => 'High Court of Sikkim',
        '16_20' => 'High Court of Tripura',
        '5_15' => 'High Court of Uttarakhand',
        '33_10' => 'Madras High Court',
        '10_8' => 'Patna High Court',
    ];

    public const ATTRIBUTION = 'eCourts judgments portal (judgments.ecourts.gov.in), via the Indian High Court Judgments open dataset (AWS Open Data, CC-BY-4.0).';

    public function type(): string
    {
        return LegalSource::ORIGIN_HIGH_COURT;
    }

    protected function bucketName(): string
    {
        return (string) config('legalworkspace.ai.library.open_data.high_court_bucket');
    }

    public function rules(): array
    {
        return [
            'year' => ['required', 'integer', 'between:1950,'.now()->year],
            'court' => ['required', 'string', Rule::in(array_keys(self::COURTS))],
            'bench' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'limit' => ['required', 'integer', 'between:1,'.(int) config('legalworkspace.ai.library.open_data.max_per_run', 100)],
            'offset' => ['nullable', 'integer', 'between:0,100000'],
            'min_size_kb' => ['nullable', 'integer', 'between:0,5000'],
        ];
    }

    /** @return list<string> bench folders of a court for a year */
    public function benches(int $year, string $court): array
    {
        $prefix = "data/pdf/year={$year}/court={$court}/";
        $listing = $this->bucket->list($this->bucketName(), $prefix, true, 1000);

        return array_values(array_filter(array_map(
            fn (string $p) => preg_match('/bench=([A-Za-z0-9_\-]+)\/$/', $p, $m) ? $m[1] : null,
            $listing['prefixes'],
        )));
    }

    public function candidates(array $params): array
    {
        $folder = "year={$params['year']}/court={$params['court']}/bench={$params['bench']}";
        $offset = (int) ($params['offset'] ?? 0);
        $minimum = (int) ($params['min_size_kb'] ?? 0) * 1024;
        $seen = 0;
        $objects = $this->bucket->objects($this->bucketName(), "data/pdf/{$folder}/", (int) $params['limit'], function (array $object) use (&$seen, $offset, $minimum) {
            return str_ends_with($object['key'], '.pdf') && $object['size'] >= $minimum && $seen++ >= $offset;
        });

        return array_map(fn (array $o) => [
            'id' => "{$params['year']}/{$params['court']}/{$params['bench']}/".substr(basename($o['key']), 0, -4),
            'key' => $o['key'],
            'size' => $o['size'],
            'etag' => $o['etag'],
        ], $objects);
    }

    public function locate(string $externalId): array
    {
        $parts = explode('/', $externalId);
        if (count($parts) !== 4 || ! ctype_digit($parts[0]) || ! isset(self::COURTS[$parts[1]])
            || ! preg_match('/^[A-Za-z0-9_\-]+$/', $parts[2]) || ! preg_match('/^[A-Za-z0-9_.\-]+$/', $parts[3])) {
            throw new LegalImportException(LegalImportException::INVALID);
        }
        [$year, $court, $bench, $name] = $parts;

        return [
            'candidate' => ['id' => $externalId, 'key' => "data/pdf/year={$year}/court={$court}/bench={$bench}/{$name}.pdf", 'size' => 0, 'etag' => null],
            'params' => ['year' => (int) $year, 'court' => $court, 'bench' => $bench],
        ];
    }

    public function remoteVersion(string $externalId): ?string
    {
        return $this->bucket->version($this->bucketName(), $this->locate($externalId)['candidate']['key']);
    }

    public function fetch(array $candidate, array $params): array
    {
        [$year, $court, $bench, $name] = explode('/', $candidate['id'], 4);
        $record = $this->metadata("metadata/json/year={$year}/court={$court}/bench={$bench}/{$name}.json");
        $html = $record['raw_html'];

        $heading = preg_match('/<font[^>]*>(.*?)<\/button>/isu', $html, $m) ? self::plain($m[1]) : null;
        if ($heading === null) {
            throw new LegalImportException(LegalImportException::METADATA_INVALID);
        }
        // "CONT.CAS(C)/5/2024 of MD. ALTAF Vs SHRI RAJESH KUMAR & ANR."
        $caseNumber = null;
        $title = $heading;
        if (preg_match('/^(\S.{0,80}?)\s+of\s+(.+)$/su', $heading, $m) && preg_match('/\d/', $m[1])) {
            $caseNumber = trim($m[1]);
            $title = $m[2];
        }
        $title = self::parties($title);
        $cnr = self::detail($html, 'CNR');
        $caseNumber ??= $cnr;
        if ($caseNumber === null) {
            throw new LegalImportException(LegalImportException::METADATA_INVALID);
        }

        $judge = preg_match('/<strong>\s*Judge\s*:(.*?)<\/strong>/isu', $html, $m) ? self::plain($m[1]) : null;
        $courtName = is_string($record['court_name'] ?? null) && trim($record['court_name']) !== '' ? trim($record['court_name']) : self::COURTS[$court];

        $pdf = $this->pdfText($candidate['key']);
        $this->text->assertMatches($pdf['text'], array_filter([$caseNumber, $cnr]), $title);

        // The file is one order of the case and is named after that order's date; the portal's "Decision Date"
        // can be another order's. A date is recorded only when the text itself states it.
        $decided = null;
        $candidates = [preg_match('/_(\d{4}-\d{2}-\d{2})$/', $name, $m) ? $m[1] : null, self::date(self::detail($html, 'Decision Date'))];
        foreach (array_filter($candidates) as $date) {
            if (JudgmentText::mentionsDate($pdf['text'], $date)) {
                $decided = $date;
                break;
            }
        }

        return [
            'kind' => LegalSource::KIND_JUDGMENT,
            'title' => $title,
            'citations' => [],
            'court' => mb_substr($courtName, 0, 200),
            'decided_on' => $decided,
            'year' => $decided !== null ? (int) substr($decided, 0, 4) : (int) $year,
            'case_number' => mb_substr($caseNumber, 0, 200),
            'bench' => $judge !== null ? mb_substr($judge, 0, 500) : null,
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
