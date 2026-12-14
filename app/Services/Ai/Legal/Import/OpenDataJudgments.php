<?php

namespace App\Services\Ai\Legal\Import;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * Shared parts of the two open-data judgment adapters: the datasets publish,
 * for every judgment, a PDF and a small JSON record whose `raw_html` is the
 * result row of the eCourts judgment portal.
 */
abstract class OpenDataJudgments implements JudgmentSource
{
    public const LICENSE = 'CC-BY-4.0';

    public function __construct(
        protected readonly OpenDataBucket $bucket,
        protected readonly JudgmentText $text,
    ) {}

    abstract protected function bucketName(): string;

    protected function maxPdfBytes(): int
    {
        return (int) config('legalworkspace.ai.library.open_data.max_pdf_kb', 8192) * 1024;
    }

    /** @return array<string, mixed> the decoded metadata record */
    protected function metadata(string $key): array
    {
        $object = $this->bucket->get($this->bucketName(), $key, 2 * 1024 * 1024);
        $record = $object !== null ? json_decode($object['body'], true) : null;
        if (! is_array($record) || ! is_string($record['raw_html'] ?? null)) {
            throw new LegalImportException(LegalImportException::METADATA_INVALID);
        }

        return $record;
    }

    /** @return array{text: string, etag: ?string} */
    protected function pdfText(string $key): array
    {
        $object = $this->bucket->get($this->bucketName(), $key, $this->maxPdfBytes());
        if ($object === null) {
            throw new LegalImportException(LegalImportException::PDF_MISSING);
        }
        if (! str_starts_with(ltrim($object['body']), '%PDF')) {
            throw new LegalImportException(LegalImportException::PDF_UNREADABLE);
        }

        return ['text' => $this->text->fromPdf($object['body'])['text'], 'etag' => $object['etag']];
    }

    /** "Decision Date" → "25-09-2024" from the portal's details line. */
    protected static function detail(string $html, string $label): ?string
    {
        if (! preg_match('/'.preg_quote($label, '/').'\s*:\s*<\/span>\s*<font[^>]*>(.*?)<\/font>/isu', $html, $m)) {
            return null;
        }

        return self::plain($m[1]);
    }

    protected static function plain(?string $html): ?string
    {
        $text = html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return $text !== '' ? $text : null;
    }

    /** "25-09-2024" → "2024-09-25"; anything else → null (never guessed). */
    protected static function date(?string $value): ?string
    {
        if ($value === null || ! preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', trim($value), $m) || ! checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return null;
        }
        try {
            return Carbon::createFromFormat('!d-m-Y', trim($value))->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    /** "A versus B" / "A Vs B" / "A VS. B" → "A v. B". */
    protected static function parties(string $title): string
    {
        $title = (string) preg_replace('/\s+(versus|vs\.?|v\/s\.?)\s+/iu', ' v. ', $title);

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $title)), 0, 250);
    }
}
