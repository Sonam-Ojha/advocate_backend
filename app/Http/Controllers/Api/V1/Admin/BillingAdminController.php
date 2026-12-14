<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\BillingAuditType;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\BillingAudit;
use App\Models\BillingSetting;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\BillingAuditLog;
use App\Services\Billing\BillingPresenter;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\Gateways\PaymentGateways;
use App\Services\Billing\SubscriberDirectory;
use App\Services\Billing\SubscriptionAccess;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Super Admin: subscription dashboard, billing settings (enforcement, trial,
 * grace, reminder days), payment history and the audit log (Phase 11).
 * Counts and account-level data only: never practice data.
 */
class BillingAdminController extends Controller
{
    public function __construct(
        private readonly BillingSettings $settings,
        private readonly BillingPresenter $present,
        private readonly BillingAuditLog $audit,
    ) {}

    /** GET /api/v1/admin/billing/overview */
    public function overview(Request $request, SubscriberDirectory $directory, SubscriptionAccess $access, PaymentGateways $gateways): JsonResponse
    {
        $tz = $this->settings->timezone();
        $now = CarbonImmutable::now();
        $days = max(1, min(90, (int) $request->query('days', '30')));

        // Upcoming expirations: trials and paid periods ending soon, without valid complimentary access.
        $upcoming = Subscription::query()->with(['user', 'plan'])
            ->whereBetween('ends_at', [$now, $now->addDays($days)])
            ->whereHas('user')
            ->whereDoesntHave('user.complimentaryAccesses', fn (Builder $q) => $q->current())
            ->orderBy('ends_at')->limit(10)->get()
            ->map(fn (Subscription $subscription) => [
                'user' => $this->present->maskedPerson($subscription->user),
                'status' => $subscription->status->value,
                'plan' => $subscription->plan?->localizedName(),
                'ends_at' => $subscription->ends_at->toIso8601String(),
                'days_left' => $this->settings->daysUntil($subscription->ends_at, $now),
            ])->all();

        $paid = fn () => Payment::query()->where('status', PaymentStatus::Paid);
        $monthStart = $now->setTimezone($tz)->startOfMonth();

        // Revenue by month (billing timezone), last six months.
        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $month = $monthStart->subMonths($i);
            $months[$month->format('Y-m')] = ['month' => $month->format('Y-m'), 'amount_minor' => 0, 'payments' => 0];
        }
        foreach ($paid()->where('paid_at', '>=', $monthStart->subMonths(5)->utc())->get(['paid_at', 'amount_minor']) as $payment) {
            $key = CarbonImmutable::instance($payment->paid_at)->setTimezone($tz)->format('Y-m');
            if (isset($months[$key])) {
                $months[$key]['amount_minor'] += $payment->amount_minor;
                $months[$key]['payments']++;
            }
        }

        return ApiResponse::success([
            'counts' => $directory->counts(),
            'upcoming_days' => $days,
            'upcoming' => $upcoming,
            'revenue' => [
                'currency' => $this->settings->currency(),
                'total_minor' => (int) $paid()->sum('amount_minor'),
                'this_month_minor' => (int) $paid()->where('paid_at', '>=', $monthStart->utc())->sum('amount_minor'),
                'paid_payments' => $paid()->count(),
                'failed_payments' => Payment::query()->where('status', PaymentStatus::Failed)->count(),
                'by_month' => array_values($months),
            ],
            'settings' => $this->settings->payload(),
            'payments' => [...$gateways->payload(), 'configured' => $gateways->configuredKey()],
        ]);
    }

    /** GET /api/v1/admin/billing/settings */
    public function settings(): JsonResponse
    {
        return ApiResponse::success($this->settings->payload());
    }

    /** PUT /api/v1/admin/billing/settings */
    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enforcement_enabled' => ['required', 'boolean'],
            'trial_enabled' => ['required', 'boolean'],
            'trial_days' => ['required', 'integer', 'min:0', 'max:365'],
            'grace_days' => ['required', 'integer', 'min:0', 'max:60'],
            'reminder_days' => ['present', 'array', 'max:6'],
            'reminder_days.*' => ['integer', 'distinct', 'min:1', 'max:60'],
        ]);
        $data['reminder_days'] = array_values(array_map('intval', $data['reminder_days']));
        rsort($data['reminder_days']);

        $before = $this->settings->payload();
        $setting = BillingSetting::query()->first() ?? new BillingSetting;
        $setting->fill([...$data, 'updated_by' => $request->user()->id])->save();
        $after = $this->settings->payload();

        $changes = [];
        foreach (array_keys($data) as $key) {
            if ($before[$key] !== $after[$key]) {
                $changes[$key] = ['from' => $before[$key], 'to' => $after[$key]];
            }
        }
        if ($changes !== []) {
            $this->audit->record(BillingAuditType::SettingsUpdated, null, $request->user(), ['changes' => $changes]);
        }

        return ApiResponse::success($after, __('billing.settings_saved'));
    }

    /** GET /api/v1/admin/billing/payments — status, search (name, email, phone), from, to, page. */
    public function payments(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::enum(PaymentStatus::class)],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $tz = $this->settings->timezone();
        $search = trim((string) ($data['search'] ?? ''));

        $page = Payment::query()->with(['user', 'invoice'])
            ->when($data['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            ->when($search !== '', fn (Builder $q) => $q->whereHas('user', fn (Builder $u) => $this->searchUsers($u, $search)))
            ->when($data['from'] ?? null, fn (Builder $q, $from) => $q->where('created_at', '>=', CarbonImmutable::parse($from, $tz)->startOfDay()->utc()))
            ->when($data['to'] ?? null, fn (Builder $q, $to) => $q->where('created_at', '<=', CarbonImmutable::parse($to, $tz)->endOfDay()->utc()))
            ->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (Payment $payment) => $this->present->payment($payment, true)));
    }

    /** GET /api/v1/admin/billing/audit — type, search (advocate name, email, phone), page. */
    public function auditLog(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['nullable', Rule::enum(BillingAuditType::class)],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim((string) ($data['search'] ?? ''));

        $page = BillingAudit::query()->with(['user', 'actor'])
            ->when($data['type'] ?? null, fn (Builder $q, $type) => $q->where('type', $type))
            ->when($search !== '', fn (Builder $q) => $q->whereHas('user', fn (Builder $u) => $this->searchUsers($u, $search)))
            ->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (BillingAudit $entry) => BillingAuditLog::present($entry)));
    }

    /** @param  Builder<User>  $query */
    private function searchUsers(Builder $query, string $search): void
    {
        $digits = (string) preg_replace('/\D/', '', $search);
        $query->where(function (Builder $w) use ($search, $digits) {
            Like::any($w, ['users.name', 'users.email'], $search);
            if (strlen($digits) >= 3) {
                $w->orWhere('users.phone', 'like', '%'.$digits.'%');
            }
        });
    }
}
