<?php

namespace Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Knowledge base test data: a fake public open-data bucket (listing, metadata
 * records and judgment PDFs served through Http::fake) and fake local
 * embeddings. Nothing here calls a real service.
 */
trait LegalImportTestHelpers
{
    protected const SC_BUCKET = 'https://indian-supreme-court-judgments.s3.ap-south-1.amazonaws.com';

    protected const HC_BUCKET = 'https://indian-high-court-judgments.s3.ap-south-1.amazonaws.com';

    /**
     * A small, valid one-page PDF with a text layer (what the datasets serve for a judgment).
     *
     * @param  list<string>  $lines
     */
    protected function pdfWithText(array $lines): string
    {
        $stream = "BT\n/F1 11 Tf\n14 TL\n50 780 Td\n";
        foreach ($lines as $line) {
            $stream .= '('.strtr($line, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']).") Tj\nT*\n";
        }
        $stream .= 'ET';
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n{$object}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    /**
     * The listing XML of a public bucket.
     *
     * @param  list<array{key: string, etag?: string, size?: int}>  $objects
     * @param  list<string>  $prefixes
     */
    protected function bucketListing(array $objects, array $prefixes = []): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><ListBucketResult><IsTruncated>false</IsTruncated>';
        foreach ($objects as $object) {
            $xml .= '<Contents><Key>'.$object['key'].'</Key><ETag>&quot;'.($object['etag'] ?? 'etag-1').'&quot;</ETag><Size>'.($object['size'] ?? 200000).'</Size></Contents>';
        }
        foreach ($prefixes as $prefix) {
            $xml .= '<CommonPrefixes><Prefix>'.$prefix.'</Prefix></CommonPrefixes>';
        }

        return $xml.'</ListBucketResult>';
    }

    /** The metadata record of a Supreme Court judgment, as the dataset publishes it. */
    protected function supremeCourtRecord(string $parties, string $neutral, string $reported, string $date, string $caseNumber, string $coram = 'A. JUDGE, B. JUDGE'): string
    {
        [$year, $number] = [substr($neutral, 0, 4), preg_replace('/\D+/', '', substr($neutral, 4))];

        return (string) json_encode([
            'nc_display' => "{$year}INSC{$number}",
            'raw_html' => "<button type='button' role='link' aria-label=\" {$parties} pdf\" onclick=x><font size='4'><strong>".strtoupper($parties)
                ."</strong>- <span class='escrText'>{$reported}</span><span class='ncDisplay'>{$neutral}</span></button></font><br>"
                ."<strong>Coram : {$coram}<sup class=\"tooltip-sup\">*</sup></strong><br> Issue for Consideration Whether the appeal should be allowed.<br>"
                ."<strong class='caseDetailsTD' ><span style='color:#212F3D' > Decision Date :</span><font color='green'> {$date}</font>"
                ."<span style='color:#212F3D' > | Case No :</span><font color='green'> {$caseNumber}</font>"
                ."<span style='color:#212F3D' > | Disposal Nature :</span><font color='green'> Dismissed</font></strong>",
        ]);
    }

    /** The metadata record of a High Court order, as the dataset publishes it. */
    protected function highCourtRecord(string $heading, string $judge, string $cnr, string $decisionDate, string $court = 'High Court of Delhi'): string
    {
        return (string) json_encode([
            'court_code' => '7~26',
            'court_name' => $court,
            'raw_html' => "<button type='button' role='link' onclick=x><font size='3'>{$heading}</button></font><br><strong>Judge : {$judge}</strong><br> snippet<br>"
                ."<strong class='caseDetailsTD' ><span style='color:#212F3D'> CNR :</span><font color='green'> {$cnr}</font>"
                ."<span style='color:#212F3D' > | Decision Date :</span><font color='green'> {$decisionDate}</font></strong>",
        ]);
    }

    /** @var array<string, array{listings: array<string, string>, objects: array<string, array{0: string, 1?: string}|null>}> */
    private array $fakeBuckets = [];

    /**
     * Serves a fake bucket: listings by prefix and objects by key. Calling it again for the
     * same bucket replaces what it serves (Http::fake keeps the first stub for a URL).
     *
     * @param  array<string, string>  $listings  prefix => XML
     * @param  array<string, array{0: string, 1?: string}|null>  $objects  key => [body, etag] (null = missing)
     */
    protected function fakeBucket(string $bucket, array $listings, array $objects): void
    {
        $registered = isset($this->fakeBuckets[$bucket]);
        $this->fakeBuckets[$bucket] = ['listings' => $listings, 'objects' => $objects];
        if ($registered) {
            return;
        }

        Http::fake([$bucket.'/*' => function (Request $request) use ($bucket) {
            ['listings' => $listings, 'objects' => $objects] = $this->fakeBuckets[$bucket];
            $url = urldecode($request->url());
            $path = ltrim((string) parse_url($url, PHP_URL_PATH), '/');
            if ($path === '') {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

                return Http::response($listings[$query['prefix'] ?? ''] ?? $this->bucketListing([]), 200, ['Content-Type' => 'application/xml']);
            }
            if (! array_key_exists($path, $objects) || $objects[$path] === null) {
                return Http::response('', 404);
            }

            return Http::response($request->method() === 'HEAD' ? '' : $objects[$path][0], 200, ['ETag' => '"'.($objects[$path][1] ?? 'etag-1').'"']);
        }]);
    }

    /**
     * Fake local embeddings: one dimension per keyword (1 when the text contains it), so
     * passages and questions about the same thing are close. Returns nothing real.
     *
     * @param  list<string>  $keywords
     */
    protected function fakeEmbeddings(array $keywords): void
    {
        Http::fake([
            'localhost:11434/api/tags' => Http::response(['models' => [['name' => 'llama3.2:latest'], ['name' => 'nomic-embed-text:latest']]]),
            'localhost:11434/api/embed' => fn (Request $request) => Http::response(['embeddings' => array_map(
                fn (string $text) => [...array_map(fn (string $k) => str_contains(mb_strtolower($text), $k) ? 1.0 : 0.0, $keywords), 0.05],
                $request['input'],
            )]),
        ]);
    }
}
