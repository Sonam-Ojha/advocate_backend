<?php

namespace App\Services\Analytics;

use App\Enums\ExpenseCategory;
use App\Models\BusinessExpense;
use App\Models\User;
use App\Services\Admin\AdminAudit;
use App\Support\Api\ApiAbort;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Platform business expenses (Phase 17, D17, §22). The only writer of `business_expenses`: record, void (reason) and replace
 * (void + new row pointing back through `replaces_id`, in one transaction). Amounts are never edited and rows never deleted;
 * every write is in the admin audit log (module `expenses`).
 */
final class BusinessExpenses
{
    public function __construct(private readonly AdminAudit $audit) {}

    /**
     * @param  array{category: string, amount_minor: int, currency?: ?string, spent_on: string, vendor?: ?string, reference?: ?string, notes?: ?string}  $data
     */
    public function record(array $data, User $actor, ?BusinessExpense $replaces = null): BusinessExpense
    {
        $expense = BusinessExpense::query()->create([
            'category' => ExpenseCategory::from($data['category']),
            'amount_minor' => (int) $data['amount_minor'],
            'currency' => strtoupper((string) ($data['currency'] ?? AnalyticsQueries::currency())),
            'spent_on' => $data['spent_on'],
            'vendor' => $data['vendor'] ?? null,
            'reference' => $data['reference'] ?? null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
            'replaces_id' => $replaces?->id,
        ]);
        $this->audit->record($replaces === null ? 'expenses.create' : 'expenses.replace', 'expenses',
            ['type' => 'business_expense', 'uuid' => $expense->uuid],
            $replaces === null ? null : ['replaces' => $replaces->uuid], $this->auditValues($expense));

        return $expense;
    }

    public function void(BusinessExpense $expense, string $reason, User $actor): BusinessExpense
    {
        return DB::transaction(function () use ($expense, $reason, $actor) {
            $locked = BusinessExpense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();
            if ($locked->isVoided()) {
                ApiAbort::with(__('analytics.errors.expense_voided'), 'expense_already_voided', 409);
            }
            $locked->forceFill(['voided_at' => now(), 'voided_by' => $actor->id, 'void_reason' => $reason])->save();
            $this->audit->record('expenses.void', 'expenses', ['type' => 'business_expense', 'uuid' => $locked->uuid],
                $this->auditValues($expense), [...$this->auditValues($locked), 'voided' => true], $reason);

            return $locked;
        });
    }

    /** Corrects an expense: the old row is voided with the reason, the new one points back to it. */
    public function replace(BusinessExpense $expense, array $data, string $reason, User $actor): BusinessExpense
    {
        return DB::transaction(function () use ($expense, $data, $reason, $actor) {
            $old = $this->void($expense, $reason, $actor);

            return $this->record($data, $actor, $old);
        });
    }

    /**
     * @param  array{from?: ?string, to?: ?string, category?: ?string, status?: ?string, search?: ?string}  $filters
     * @return Builder<BusinessExpense>
     */
    public function query(array $filters): Builder
    {
        $status = $filters['status'] ?? 'active';

        return BusinessExpense::query()
            ->when($filters['from'] ?? null, fn (Builder $q, $v) => $q->where('spent_on', '>=', $v))
            ->when($filters['to'] ?? null, fn (Builder $q, $v) => $q->where('spent_on', '<=', $v.' 23:59:59'))
            ->when($filters['category'] ?? null, fn (Builder $q, $v) => $q->where('category', $v))
            ->when($status === 'active', fn (Builder $q) => $q->whereNull('voided_at'))
            ->when($status === 'voided', fn (Builder $q) => $q->whereNotNull('voided_at'))
            ->when(trim((string) ($filters['search'] ?? '')) !== '', function (Builder $q) use ($filters) {
                Like::any($q, ['vendor', 'reference'], trim((string) $filters['search']));
            });
    }

    /**
     * Monthly totals per category of non-voided expenses in the analytics currency (others counted apart).
     *
     * @return array<string, mixed>
     */
    public function monthly(AnalyticsRange $range, ?string $category = null): array
    {
        $currency = AnalyticsQueries::currency();
        $month = SqlDates::month(SqlDates::day('spent_on'));
        $base = fn () => BusinessExpense::query()->toBase()->whereNull('voided_at')
            ->where('spent_on', '>=', $range->fromDate())->where('spent_on', '<=', $range->toDate().' 23:59:59')
            ->when($category, fn ($q, $v) => $q->where('category', $v));
        $rows = $base()->where('currency', $currency)
            ->selectRaw("{$month} as month, category, SUM(amount_minor) as total, COUNT(*) as entries")
            ->groupByRaw("{$month}, category")->get();

        $months = [];
        foreach ($range->months() as $m) {
            $months[$m] = ['month' => $m, 'total_minor' => 0, 'entries' => 0, 'by_category' => array_fill_keys(ExpenseCategory::values(), 0)];
        }
        $byCategory = array_fill_keys(ExpenseCategory::values(), 0);
        foreach ($rows as $row) {
            if (! isset($months[$row->month])) {
                continue;
            }
            $months[$row->month]['total_minor'] += (int) $row->total;
            $months[$row->month]['entries'] += (int) $row->entries;
            $months[$row->month]['by_category'][$row->category] = ($months[$row->month]['by_category'][$row->category] ?? 0) + (int) $row->total;
            $byCategory[$row->category] = ($byCategory[$row->category] ?? 0) + (int) $row->total;
        }
        $other = $base()->where('currency', '<>', $currency)->selectRaw('currency, SUM(amount_minor) as total, COUNT(*) as entries')
            ->groupBy('currency')->get()->map(fn ($r) => ['currency' => $r->currency, 'total_minor' => (int) $r->total, 'entries' => (int) $r->entries])->all();

        return [
            'currency' => $currency,
            'total_minor' => array_sum($byCategory),
            'by_category' => array_map(fn (ExpenseCategory $c) => ['category' => $c->value, 'label' => $c->label(), 'total_minor' => $byCategory[$c->value] ?? 0], ExpenseCategory::cases()),
            'by_month' => array_values($months),
            'other_currencies' => $other,
        ];
    }

    /** @return array<string, mixed> */
    public function payload(BusinessExpense $e): array
    {
        return [
            'uuid' => $e->uuid,
            'category' => $e->category->value,
            'category_label' => $e->category->label(),
            'amount_minor' => $e->amount_minor,
            'currency' => $e->currency,
            'spent_on' => substr((string) $e->spent_on, 0, 10),
            'vendor' => $e->vendor,
            'reference' => $e->reference,
            'notes' => $e->notes,
            'created_by' => $e->creator === null ? null : ['uuid' => $e->creator->uuid, 'name' => $e->creator->name],
            'created_at' => $e->created_at?->toIso8601String(),
            'voided' => $e->isVoided(),
            'voided_at' => $e->voided_at?->toIso8601String(),
            'voided_by' => $e->voider === null ? null : ['uuid' => $e->voider->uuid, 'name' => $e->voider->name],
            'void_reason' => $e->void_reason,
            'replaces' => $e->replaces?->uuid,
            'label' => 'recorded',
        ];
    }

    /** @return array<string, mixed> */
    private function auditValues(BusinessExpense $e): array
    {
        return [
            'category' => $e->category->value,
            'amount_minor' => $e->amount_minor,
            'currency' => $e->currency,
            'spent_on' => substr((string) $e->spent_on, 0, 10),
            'vendor' => $e->vendor,
            'reference' => $e->reference,
        ];
    }
}
