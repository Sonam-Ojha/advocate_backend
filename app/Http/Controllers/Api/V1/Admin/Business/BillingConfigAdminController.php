<?php

namespace App\Http\Controllers\Api\V1\Admin\Business;

use App\Enums\BillingAuditType;
use App\Http\Controllers\Controller;
use App\Models\BillingSetting;
use App\Services\Admin\AdminAudit;
use App\Services\Billing\BillingAuditLog;
use App\Services\Billing\BillingSettings;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Billing and tax settings (D12) and renewal reminder settings (D11) for the Super Admin (Phase 17 group B).
 * `admin:billing.view` to read, `admin:billing.edit` + re-authentication to save. Nothing about GST is hardcoded: the
 * seller, GSTIN, tax label and percent are what the owner enters, and `tax_invoice_ready` stays off until the owner has
 * verified the tax configuration. Saved values go into the single `billing_settings` row (BillingSettings reads them).
 */
class BillingConfigAdminController extends Controller
{
    public function __construct(
        private readonly BillingSettings $settings,
        private readonly BillingAuditLog $audit,
        private readonly AdminAudit $adminAudit,
    ) {}

    /** GET /admin/billing-settings/invoices */
    public function invoices(): JsonResponse
    {
        return ApiResponse::success($this->settings->invoicePayload());
    }

    /** PUT /admin/billing-settings/invoices */
    public function updateInvoices(Request $request): JsonResponse
    {
        $data = $request->validate([
            'seller_name' => ['nullable', 'string', 'max:160'],
            'seller_address' => ['nullable', 'string', 'max:500'],
            'seller_state' => ['nullable', 'string', 'max:80'],
            // GSTIN format: 2 digits, 10-character PAN, entity digit, Z, check character (shape check only).
            'seller_gstin' => ['nullable', 'string', 'size:15', 'regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][0-9A-Z]Z[0-9A-Z]$/'],
            'tax_label' => ['nullable', 'string', 'max:40'],
            'tax_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'invoice_prefix' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9-]+$/'],
            'tax_invoice_ready' => ['required', 'boolean'],
        ], [], (array) __('payments_admin.attributes'));
        if ($data['tax_invoice_ready'] && (empty($data['seller_gstin']) || empty($data['seller_name']) || empty($data['seller_state']))) {
            return ApiResponse::error(__('payments_admin.errors.tax_details_missing'), 'tax_details_missing', 422);
        }

        $before = $this->settings->invoicePayload();
        $this->save($data, BillingAuditType::InvoiceSettingsUpdated, $request);
        $after = $this->settings->invoicePayload();
        $this->adminAudit->record('billing.invoice_settings_updated', 'billing', ['type' => 'settings'],
            $this->strip($before), $this->strip($after));

        return ApiResponse::success($after, __('payments_admin.settings_saved'));
    }

    /** GET /admin/billing-settings/reminders */
    public function reminders(): JsonResponse
    {
        return ApiResponse::success($this->settings->reminderPayload());
    }

    /** PUT /admin/billing-settings/reminders {reminder_days, after_expiry_days, reminder_channels} */
    public function updateReminders(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reminder_days' => ['present', 'array', 'max:10'],
            'reminder_days.*' => ['integer', 'distinct', 'min:0', 'max:90'],
            'after_expiry_days' => ['present', 'array', 'max:10'],
            'after_expiry_days.*' => ['integer', 'distinct', 'min:1', 'max:90'],
            'reminder_channels' => ['present', 'array'],
            'reminder_channels.*' => ['string', Rule::in(['in_app', 'push', 'email', 'sms', 'whatsapp'])],
        ], [], (array) __('payments_admin.attributes'));
        $days = array_values(array_map('intval', $data['reminder_days']));
        rsort($days);
        $after = array_values(array_map('intval', $data['after_expiry_days']));
        sort($after);
        // In-app is always on and not stored.
        $channels = array_values(array_unique(array_diff($data['reminder_channels'], ['in_app'])));

        $before = $this->settings->reminderPayload();
        $this->save(['reminder_days' => $days, 'after_expiry_days' => $after, 'reminder_channels' => $channels], BillingAuditType::ReminderSettingsUpdated, $request);
        $payload = $this->settings->reminderPayload();
        $this->adminAudit->record('billing.reminder_settings_updated', 'billing', ['type' => 'settings'],
            $this->strip($before), $this->strip($payload));

        return ApiResponse::success($payload, __('payments_admin.settings_saved'));
    }

    /** @param  array<string, mixed>  $values */
    private function save(array $values, BillingAuditType $type, Request $request): void
    {
        DB::transaction(function () use ($values, $type, $request) {
            $row = BillingSetting::query()->lockForUpdate()->first() ?? new BillingSetting;
            $changes = [];
            foreach ($values as $key => $value) {
                $old = $row->getAttribute($key);
                $row->setAttribute($key, $value);
                if ($row->isDirty($key)) {
                    $changes[$key] = ['from' => $old, 'to' => $row->getAttribute($key)];
                }
            }
            $row->updated_by = $request->user()->id;
            $row->save();
            if ($changes !== []) {
                $this->audit->record($type, null, $request->user(), ['changes' => $changes]);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function strip(array $payload): array
    {
        unset($payload['updated_at']);

        return $payload;
    }
}
