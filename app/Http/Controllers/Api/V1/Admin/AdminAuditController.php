<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\AdminPermission;
use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Services\Admin\AdminAudit;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The admin audit log (Phase 16, D4; SUPER_ADMIN_REQUIREMENTS §8): searchable and exportable (CSV), never editable. The
 * export is itself recorded. Entries never hold secrets (AdminAudit drops them before writing).
 */
class AdminAuditController extends Controller
{
    public function __construct(private readonly AdminAudit $audit) {}

    /** GET /api/v1/admin/audit — admin, module, action, target, result, dates, search. */
    public function index(Request $request): JsonResponse
    {
        $page = $this->query($request)->with('admin')->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (AdminAuditLog $e) => $this->payload($e)),
            'modules' => array_values(array_unique([...AdminPermission::modules(), 'admins'])),
        ]);
    }

    /** GET /api/v1/admin/audit/export — CSV of the filtered entries (at most legalworkspace.admin.export_max_rows). */
    public function export(Request $request): StreamedResponse
    {
        $query = $this->query($request)->with('admin')->orderByDesc('id')->limit((int) config('legalworkspace.admin.export_max_rows', 10000));
        $this->audit->record('audit.export', 'audit', after: ['filters' => $request->only(['module', 'action', 'result', 'from', 'to', 'search'])]);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['time', 'admin', 'admin_role', 'module', 'action', 'target_type', 'target', 'result', 'reason', 'changes', 'request_id', 'ip']);
            foreach ($query->get() as $e) {
                fputcsv($out, array_map([$this, 'cell'], [
                    $e->created_at?->toIso8601String(), $e->admin?->email, $e->admin_role, $e->module, $e->action, $e->target_type,
                    $e->target_uuid, $e->result, $e->reason, $e->changes === null ? '' : json_encode($e->changes, JSON_UNESCAPED_UNICODE),
                    $e->request_id, $e->ip_address,
                ]));
            }
            fclose($out);
        }, 'admin-audit-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /** Spreadsheet formula injection guard. */
    public function cell(mixed $value): string
    {
        $text = (string) ($value ?? '');

        return $text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$text : $text;
    }

    /** @return Builder<AdminAuditLog> */
    private function query(Request $request): Builder
    {
        $data = $request->validate([
            'module' => ['nullable', 'string', 'max:40'],
            'action' => ['nullable', 'string', 'max:100'],
            'result' => ['nullable', Rule::in(['succeeded', 'refused', 'failed'])],
            'admin' => ['nullable', 'uuid'],
            'target' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $tz = (string) config('legalworkspace.admin.timezone', 'Asia/Kolkata');

        return AdminAuditLog::query()
            ->when($data['module'] ?? null, fn (Builder $q, $v) => $q->where('module', $v))
            ->when($data['action'] ?? null, fn (Builder $q, $v) => $q->where('action', $v))
            ->when($data['result'] ?? null, fn (Builder $q, $v) => $q->where('result', $v))
            ->when($data['target'] ?? null, fn (Builder $q, $v) => $q->where('target_uuid', $v))
            ->when($data['admin'] ?? null, fn (Builder $q, $v) => $q->whereHas('admin', fn (Builder $a) => $a->where('uuid', $v)))
            ->when($data['from'] ?? null, fn (Builder $q, $v) => $q->where('created_at', '>=', Carbon::parse($v, $tz)->startOfDay()->utc()))
            ->when($data['to'] ?? null, fn (Builder $q, $v) => $q->where('created_at', '<=', Carbon::parse($v, $tz)->endOfDay()->utc()))
            ->when(trim((string) ($data['search'] ?? '')) !== '', fn (Builder $q) => $q->where(function (Builder $w) use ($data) {
                Like::any($w, ['action', 'reason', 'target_uuid'], trim((string) $data['search']));
                $w->orWhereHas('admin', fn (Builder $a) => Like::any($a, ['name', 'email'], trim((string) $data['search'])));
            }));
    }

    /** @return array<string, mixed> */
    private function payload(AdminAuditLog $e): array
    {
        return [
            'uuid' => $e->uuid,
            'admin' => $e->admin === null ? null : ['uuid' => $e->admin->uuid, 'name' => $e->admin->name, 'email' => $e->admin->email],
            'admin_level' => $e->admin_level,
            'admin_role' => $e->admin_role,
            'action' => $e->action,
            'module' => $e->module,
            'target_type' => $e->target_type,
            'target_uuid' => $e->target_uuid,
            'changes' => $e->changes,
            'reason' => $e->reason,
            'result' => $e->result,
            'request_id' => $e->request_id,
            'ip_address' => $e->ip_address,
            'created_at' => $e->created_at?->toIso8601String(),
        ];
    }
}
