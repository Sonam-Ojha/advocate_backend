<?php

namespace App\Services\Finance;

use App\Enums\FeeStatus;
use App\Enums\FinanceCategory;
use App\Enums\FinanceDirection;
use App\Models\Client;
use App\Models\FinanceCustomCategory;
use App\Models\LegalCase;
use App\Services\Practice\PracticeContext;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Figures of a practice's money (Phase 13), always computed from the rows:
 *
 *   income   = client payments received (not voided, by the date paid,
 *              advances included) + other income entries
 *   expenses = expense entries
 *   net      = income − expenses            (cash basis: money in, money out)
 *   pending  = balance of issued fees today (total − paid), overdue = the part
 *              whose due date has passed
 *
 * Portable SQL only (sums and GROUP BY on plain columns; months are bucketed
 * in PHP). Every method takes the reader's PracticeContext: figures of another
 * practice cannot be asked for.
 */
class FinanceReports
{
    public const MAX_RANGE_DAYS = 1830;

    public function __construct(private readonly FinanceAccess $access) {}

    /**
     * @param  array<string, mixed>  $query  validated: period (month | quarter | year | last_12_months | custom), from, to
     * @return array{period: string, from: string, to: string}
     */
    public function period(PracticeContext $context, array $query): array
    {
        $today = CarbonImmutable::parse($this->access->today($context));
        $period = (string) ($query['period'] ?? (isset($query['from'], $query['to']) ? 'custom' : 'month'));
        [$from, $to] = match ($period) {
            'quarter' => [$today->firstOfQuarter(), $today->lastOfQuarter()],
            // The Indian financial year: 1 April to 31 March.
            'year' => [
                $today->month >= 4 ? $today->setDate($today->year, 4, 1) : $today->setDate($today->year - 1, 4, 1),
                $today->month >= 4 ? $today->setDate($today->year + 1, 3, 31) : $today->setDate($today->year, 3, 31),
            ],
            'last_12_months' => [$today->startOfMonth()->subMonths(11), $today->endOfMonth()],
            'custom' => [CarbonImmutable::parse((string) ($query['from'] ?? $today)), CarbonImmutable::parse((string) ($query['to'] ?? $today))],
            default => [$today->startOfMonth(), $today->endOfMonth()],
        };
        if ($from->greaterThan($to) || $from->diffInDays($to) > self::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages(['to' => __('finance.errors.range')]);
        }

        return ['period' => $period, 'from' => $from->toDateString(), 'to' => $to->toDateString()];
    }

    /** @return array<string, mixed> */
    public function summary(PracticeContext $context, string $from, string $to): array
    {
        $payments = fn () => $this->access->payments($context)->whereNull('voided_at')
            ->whereDate('paid_on', '>=', $from)->whereDate('paid_on', '<=', $to);
        $entries = fn (FinanceDirection $direction) => $this->access->entries($context)->where('direction', $direction->value)
            ->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to);

        $feeIncome = (int) $payments()->sum('amount_minor');
        $advances = (int) $payments()->where('is_advance', true)->sum('amount_minor');
        $otherIncome = (int) $entries(FinanceDirection::Income)->sum('amount_minor');
        $expenses = (int) $entries(FinanceDirection::Expense)->sum('amount_minor');

        return [
            'from' => $from,
            'to' => $to,
            'currency' => strtoupper((string) config('legalworkspace.finance.currency', 'INR')),
            'fee_income_minor' => $feeIncome,
            'advance_received_minor' => $advances,
            'other_income_minor' => $otherIncome,
            'income_minor' => $feeIncome + $otherIncome,
            'expense_minor' => $expenses,
            'net_minor' => $feeIncome + $otherIncome - $expenses,
            'payments_count' => $payments()->count(),
            'expense_by_category' => $this->byCategory($context, FinanceDirection::Expense, $from, $to),
            'income_by_category' => $this->byCategory($context, FinanceDirection::Income, $from, $to),
        ];
    }

    /** What clients owe today. @return array<string, int> */
    public function outstanding(PracticeContext $context): array
    {
        $today = $this->access->today($context);
        $open = fn () => $this->access->fees($context)->where('status', FeeStatus::Issued->value)->whereColumn('paid_minor', '<', 'total_minor');
        $balance = 'COALESCE(SUM(total_minor - paid_minor), 0) AS balance';

        return [
            'outstanding_minor' => (int) $open()->selectRaw($balance)->value('balance'),
            'unpaid_count' => $open()->count(),
            'overdue_minor' => (int) $open()->whereDate('due_date', '<', $today)->selectRaw($balance)->value('balance'),
            'overdue_count' => $open()->whereDate('due_date', '<', $today)->count(),
            'advance_minor' => (int) $this->access->payments($context)->whereNull('voided_at')
                ->selectRaw('COALESCE(SUM(amount_minor - allocated_minor), 0) AS advance')->value('advance'),
        ];
    }

    /**
     * Income and expenses month by month.
     *
     * @return array<int, array{month: string, income_minor: int, expense_minor: int, net_minor: int}>
     */
    public function monthly(PracticeContext $context, string $from, string $to): array
    {
        $start = CarbonImmutable::parse($from)->startOfMonth();
        $end = CarbonImmutable::parse($to)->endOfMonth();
        $months = [];
        for ($month = $start; $month->lessThanOrEqualTo($end) && count($months) < 61; $month = $month->addMonth()) {
            $months[$month->format('Y-m')] = ['month' => $month->format('Y-m'), 'income_minor' => 0, 'expense_minor' => 0, 'net_minor' => 0];
        }
        $add = function (iterable $rows, string $dateColumn, string $field) use (&$months) {
            foreach ($rows as $row) {
                $key = substr((string) $row->{$dateColumn}, 0, 7);
                if (isset($months[$key])) {
                    $months[$key][$field] += (int) $row->amount_minor;
                }
            }
        };
        $add($this->access->payments($context)->whereNull('voided_at')
            ->whereDate('paid_on', '>=', $start->toDateString())->whereDate('paid_on', '<=', $end->toDateString())
            ->toBase()->get(['paid_on', 'amount_minor']), 'paid_on', 'income_minor');
        foreach ([FinanceDirection::Income->value => 'income_minor', FinanceDirection::Expense->value => 'expense_minor'] as $direction => $field) {
            $add($this->access->entries($context)->where('direction', $direction)
                ->whereDate('entry_date', '>=', $start->toDateString())->whereDate('entry_date', '<=', $end->toDateString())
                ->toBase()->get(['entry_date', 'amount_minor']), 'entry_date', $field);
        }

        return array_values(array_map(fn (array $m) => [...$m, 'net_minor' => $m['income_minor'] - $m['expense_minor']], $months));
    }

    /**
     * Case-wise summary for the period: billed, received, other income, expenses, net, and what is still owed today.
     *
     * @return array<int, array<string, mixed>>
     */
    public function cases(PracticeContext $context, string $from, string $to, ?int $limit = null): array
    {
        $sum = fn ($query, string $column) => $query->whereNotNull('case_id')->selectRaw("case_id, COALESCE(SUM({$column}), 0) AS total")
            ->groupBy('case_id')->toBase()->pluck('total', 'case_id')->map(fn ($v) => (int) $v)->all();

        $billed = $sum($this->access->fees($context)->where('status', FeeStatus::Issued->value)
            ->whereDate('issue_date', '>=', $from)->whereDate('issue_date', '<=', $to), 'total_minor');
        $received = $sum($this->access->payments($context)->whereNull('voided_at')
            ->whereDate('paid_on', '>=', $from)->whereDate('paid_on', '<=', $to), 'amount_minor');
        $entry = fn (FinanceDirection $d) => $sum($this->access->entries($context)->where('direction', $d->value)
            ->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to), 'amount_minor');
        $income = $entry(FinanceDirection::Income);
        $expenses = $entry(FinanceDirection::Expense);
        $pending = $sum($this->access->fees($context)->where('status', FeeStatus::Issued->value), 'total_minor - paid_minor');

        $ids = array_unique([...array_keys($billed), ...array_keys($received), ...array_keys($income), ...array_keys($expenses), ...array_keys(array_filter($pending))]);
        $cases = LegalCase::query()->where('organization_id', $context->organization->id)->whereIn('id', $ids)->get()->keyBy('id');

        $rows = [];
        foreach ($ids as $id) {
            $case = $cases->get($id);
            if ($case === null) {
                continue;
            }
            $in = ($received[$id] ?? 0) + ($income[$id] ?? 0);
            $rows[] = [
                'case' => ['uuid' => $case->uuid, 'title' => $case->title, 'case_number' => $case->case_number],
                'billed_minor' => $billed[$id] ?? 0,
                'received_minor' => $received[$id] ?? 0,
                'other_income_minor' => $income[$id] ?? 0,
                'expense_minor' => $expenses[$id] ?? 0,
                'net_minor' => $in - ($expenses[$id] ?? 0),
                'pending_minor' => $pending[$id] ?? 0,
            ];
        }
        usort($rows, fn (array $a, array $b) => [$b['received_minor'] + $b['expense_minor'], $a['case']['title']] <=> [$a['received_minor'] + $a['expense_minor'], $b['case']['title']]);

        return $limit !== null ? array_slice($rows, 0, $limit) : $rows;
    }

    /**
     * Client-wise outstanding today.
     *
     * @return array<int, array<string, mixed>>
     */
    public function clients(PracticeContext $context, bool $onlyOwing = false): array
    {
        $today = $this->access->today($context);
        $fees = $this->access->fees($context)->where('status', FeeStatus::Issued->value)->toBase()
            ->get(['client_id', 'total_minor', 'paid_minor', 'due_date']);
        $advance = $this->access->payments($context)->whereNull('voided_at')
            ->selectRaw('client_id, COALESCE(SUM(amount_minor - allocated_minor), 0) AS advance, COALESCE(SUM(amount_minor), 0) AS received')
            ->groupBy('client_id')->toBase()->get()->keyBy('client_id');

        $rows = [];
        foreach ($fees as $fee) {
            $row = $rows[$fee->client_id] ?? ['billed_minor' => 0, 'paid_minor' => 0, 'balance_minor' => 0, 'overdue_minor' => 0, 'fees_count' => 0, 'oldest_due_date' => null];
            $balance = max(0, (int) $fee->total_minor - (int) $fee->paid_minor);
            $due = $fee->due_date !== null ? substr((string) $fee->due_date, 0, 10) : null;
            $row['billed_minor'] += (int) $fee->total_minor;
            $row['paid_minor'] += (int) $fee->paid_minor;
            $row['balance_minor'] += $balance;
            $row['fees_count']++;
            if ($balance > 0 && $due !== null) {
                if ($due < $today) {
                    $row['overdue_minor'] += $balance;
                }
                $row['oldest_due_date'] = $row['oldest_due_date'] === null ? $due : min($row['oldest_due_date'], $due);
            }
            $rows[$fee->client_id] = $row;
        }
        foreach ($advance as $clientId => $sums) {
            $rows[$clientId] ??= ['billed_minor' => 0, 'paid_minor' => 0, 'balance_minor' => 0, 'overdue_minor' => 0, 'fees_count' => 0, 'oldest_due_date' => null];
        }
        $clients = Client::query()->where('organization_id', $context->organization->id)->whereIn('id', array_keys($rows))->get()->keyBy('id');

        $result = [];
        foreach ($rows as $clientId => $row) {
            $client = $clients->get($clientId);
            if ($client === null || ($onlyOwing && $row['balance_minor'] === 0)) {
                continue;
            }
            $result[] = [
                'client' => ['uuid' => $client->uuid, 'name' => $client->name],
                ...$row,
                'received_minor' => (int) ($advance[$clientId]->received ?? 0),
                'advance_minor' => (int) ($advance[$clientId]->advance ?? 0),
            ];
        }
        usort($result, fn (array $a, array $b) => [$b['balance_minor'], $a['client']['name']] <=> [$a['balance_minor'], $b['client']['name']]);

        return $result;
    }

    /**
     * Latest money movements: payments received, other income and expenses.
     *
     * @return array<int, array<string, mixed>>
     */
    public function recent(PracticeContext $context, int $limit = 10): array
    {
        $rows = [];
        foreach ($this->access->payments($context)->whereNull('voided_at')->with(['client', 'legalCase'])
            ->orderByDesc('paid_on')->orderByDesc('id')->limit($limit)->get() as $payment) {
            $rows[] = [
                'kind' => 'payment',
                'uuid' => $payment->uuid,
                'direction' => 'income',
                'date' => $payment->paid_on->toDateString(),
                'amount_minor' => $payment->amount_minor,
                'label' => $payment->receipt_number,
                'category' => $payment->is_advance ? 'advance' : 'client_fee',
                'custom_category' => null,
                'party' => $payment->client?->name,
                'case' => $payment->legalCase?->title,
                'sort' => $payment->paid_on->toDateString().sprintf(':%012d', $payment->id),
            ];
        }
        foreach ($this->access->entries($context)->with(['customCategory', 'legalCase'])
            ->orderByDesc('entry_date')->orderByDesc('id')->limit($limit)->get() as $entry) {
            $rows[] = [
                'kind' => 'entry',
                'uuid' => $entry->uuid,
                'direction' => $entry->direction->value,
                'date' => $entry->entry_date->toDateString(),
                'amount_minor' => $entry->amount_minor,
                'label' => $entry->description,
                'category' => $entry->category->value,
                'custom_category' => $entry->customCategory?->name,
                'party' => $entry->party,
                'case' => $entry->legalCase?->title,
                'sort' => $entry->entry_date->toDateString().sprintf(':%012d', $entry->id),
            ];
        }
        usort($rows, fn (array $a, array $b) => $b['sort'] <=> $a['sort']);

        return array_map(fn (array $row) => array_diff_key($row, ['sort' => true]), array_slice($rows, 0, $limit));
    }

    /** Everything the financial dashboard shows, for one period. @return array<string, mixed> */
    public function dashboard(PracticeContext $context, array $period): array
    {
        $today = CarbonImmutable::parse($this->access->today($context));

        return [
            'period' => $period,
            'summary' => $this->summary($context, $period['from'], $period['to']),
            'outstanding' => $this->outstanding($context),
            'monthly' => $this->monthly($context, $today->startOfMonth()->subMonths(11)->toDateString(), $today->endOfMonth()->toDateString()),
            'cases' => $this->cases($context, $period['from'], $period['to'], 6),
            'recent' => $this->recent($context, 10),
        ];
    }

    /** @return array<int, array{category: string, custom_category: ?string, amount_minor: int}> */
    private function byCategory(PracticeContext $context, FinanceDirection $direction, string $from, string $to): array
    {
        $rows = $this->access->entries($context)->where('direction', $direction->value)
            ->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to)
            ->selectRaw('category, custom_category_id, COALESCE(SUM(amount_minor), 0) AS total')
            ->groupBy('category', 'custom_category_id')->toBase()->get();
        $names = FinanceCustomCategory::query()->where('organization_id', $context->organization->id)
            ->whereIn('id', $rows->pluck('custom_category_id')->filter()->all())->pluck('name', 'id');

        $result = $rows->map(fn ($row) => [
            'category' => (string) $row->category,
            'custom_category' => $row->custom_category_id !== null ? ($names[$row->custom_category_id] ?? null) : null,
            'amount_minor' => (int) $row->total,
        ])->filter(fn (array $row) => FinanceCategory::tryFrom($row['category']) !== null)
            ->sortByDesc('amount_minor')->values()->all();

        return $result;
    }
}
