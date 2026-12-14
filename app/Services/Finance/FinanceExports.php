<?php

namespace App\Services\Finance;

use App\Enums\FinanceAuditType;
use App\Services\Practice\PracticeContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * Income and expense report of a period as PDF or Excel (Phase 13). Built from
 * the same FinanceReports figures the screens show, streamed and never stored;
 * every export is written to the finance audit.
 */
class FinanceExports
{
    public const ROW_LIMIT = 5000;

    public function __construct(
        private readonly FinanceAccess $access,
        private readonly FinanceReports $reports,
        private readonly FinanceDocuments $documents,
        private readonly FinanceAuditLog $audit,
    ) {}

    /** @return array<string, mixed> */
    public function data(PracticeContext $context, string $from, string $to): array
    {
        return [
            'summary' => $this->reports->summary($context, $from, $to),
            'outstanding' => $this->reports->outstanding($context),
            'monthly' => $this->reports->monthly($context, $from, $to),
            'cases' => $this->reports->cases($context, $from, $to),
            'clients' => $this->reports->clients($context),
            'payments' => $this->access->payments($context)->whereNull('voided_at')->with(['client', 'legalCase'])
                ->whereDate('paid_on', '>=', $from)->whereDate('paid_on', '<=', $to)
                ->orderBy('paid_on')->orderBy('id')->limit(self::ROW_LIMIT)->get()->map(fn ($payment) => [
                    'paid_on' => $payment->paid_on->toDateString(),
                    'receipt_number' => $payment->receipt_number,
                    'client' => $payment->client?->name,
                    'case' => $payment->legalCase?->title,
                    'method' => $payment->method->value,
                    'reference' => $payment->reference,
                    'amount_minor' => $payment->amount_minor,
                    'unallocated_minor' => $payment->unallocatedMinor(),
                ])->all(),
            'entries' => $this->access->entries($context)->with(['customCategory', 'legalCase'])
                ->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to)
                ->orderBy('entry_date')->orderBy('id')->limit(self::ROW_LIMIT)->get()->map(fn ($entry) => [
                    'direction' => $entry->direction->value,
                    'entry_date' => $entry->entry_date->toDateString(),
                    'category' => $entry->category->value,
                    'custom_category' => $entry->customCategory?->name,
                    'description' => $entry->description,
                    'party' => $entry->party,
                    'case' => $entry->legalCase?->title,
                    'method' => $entry->method?->value,
                    'reference' => $entry->reference,
                    'amount_minor' => $entry->amount_minor,
                ])->all(),
        ];
    }

    public function response(PracticeContext $context, string $from, string $to, string $format): Response
    {
        $data = $this->data($context, $from, $to);
        [$bytes, $type, $extension] = $format === 'xlsx'
            ? [$this->documents->reportXlsx($data), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xlsx']
            : [$this->documents->reportPdf($data, $context->organization), 'application/pdf', 'pdf'];
        $this->audit->record($context->organization, $context->user, FinanceAuditType::ReportExported, 'report', null, [
            'format' => $extension, 'from' => $from, 'to' => $to,
        ]);

        return self::file($bytes, $type, "finance-report-{$from}-to-{$to}.{$extension}");
    }

    public static function file(string $bytes, string $type, string $name, bool $inline = false): Response
    {
        return response($bytes, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.preg_replace('/[^A-Za-z0-9._-]+/', '-', $name).'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
