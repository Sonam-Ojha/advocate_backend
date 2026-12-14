<?php

namespace App\Http\Controllers\Api\V1\Admin\People;

use App\Enums\PlatformRole;
use App\Enums\VerificationRequestStatus;
use App\Http\Controllers\Controller;
use App\Models\AdvocateVerificationRequest;
use App\Services\Admin\AdminAudit;
use App\Services\People\AccountStatus;
use App\Services\People\AdvocateVerification;
use App\Services\People\PeoplePayloads;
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
 * Advocate verification queue (Phase 16, D6). Review is manual — there is no automatic Bar Council check, and every payload
 * says `method: "manual"`. Documents are streamed only to admins with `verification.view`.
 */
class VerificationAdminController extends Controller
{
    public function __construct(
        private readonly AdvocateVerification $verification,
        private readonly PeoplePayloads $payloads,
        private readonly AccountStatus $accounts,
        private readonly AdminAudit $audit,
    ) {}

    /** GET /api/v1/admin/verification?status=&search=&from=&to= — queue (open requests first) with counts by status. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([...VerificationRequestStatus::values(), 'open'])],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $tz = (string) config('legalworkspace.admin.timezone', 'Asia/Kolkata');
        $search = trim((string) ($data['search'] ?? ''));

        $page = AdvocateVerificationRequest::query()->with(['user.advocateProfile', 'decider'])->withCount('documents')
            ->when($data['status'] ?? null, fn (Builder $q, $status) => $status === 'open'
                ? $q->whereIn('status', VerificationRequestStatus::open()) : $q->where('status', $status))
            ->when($search !== '', fn (Builder $q) => $q->where(function (Builder $w) use ($search) {
                Like::any($w, ['enrollment_number', 'name_on_roll', 'bar_council'], $search);
                $w->orWhereHas('user', fn (Builder $u) => Like::any($u, ['name', 'email'], $search));
            }))
            ->when($data['from'] ?? null, fn (Builder $q, $v) => $q->where('submitted_at', '>=', Carbon::parse($v, $tz)->startOfDay()->utc()))
            ->when($data['to'] ?? null, fn (Builder $q, $v) => $q->where('submitted_at', '<=', Carbon::parse($v, $tz)->endOfDay()->utc()))
            ->orderByRaw("CASE WHEN status IN ('submitted', 'needs_info') THEN 0 ELSE 1 END")->orderBy('submitted_at')->orderBy('id')
            ->paginate(Paginated::perPage($request));

        $counts = AdvocateVerificationRequest::query()->selectRaw('status, COUNT(*) as total')->groupBy('status')
            ->pluck('total', 'status')->map(fn ($n) => (int) $n);

        return ApiResponse::success([
            ...Paginated::make($page, fn (AdvocateVerificationRequest $r) => [
                ...$this->payloads->verificationRequest($r, admin: true, documentsLoaded: false),
                'documents_count' => (int) $r->documents_count,
            ]),
            'counts' => array_merge(array_fill_keys(VerificationRequestStatus::values(), 0), $counts->all()),
            'method' => 'manual',
        ]);
    }

    /** GET /api/v1/admin/verification/{request} — the request, its documents and the advocate's earlier requests. */
    public function show(string $verification): JsonResponse
    {
        $row = $this->find($verification);
        $history = AdvocateVerificationRequest::query()->with('decider')->withCount('documents')
            ->where('user_id', $row->user_id)->where('id', '!=', $row->id)->orderByDesc('id')->limit(20)->get();

        return ApiResponse::success([
            ...$this->payloads->verificationRequest($row, admin: true),
            'history' => $history->map(fn (AdvocateVerificationRequest $r) => [
                ...$this->payloads->verificationRequest($r, documentsLoaded: false),
                'documents_count' => (int) $r->documents_count,
                'decided_by' => $r->decider === null ? null : ['uuid' => $r->decider->uuid, 'name' => $r->decider->name],
            ])->values(),
        ]);
    }

    /** GET /api/v1/admin/verification/{request}/documents/{document} — streamed (no-store, nosniff); the view is audited. */
    public function document(string $verification, string $document): StreamedResponse
    {
        $row = $this->find($verification);
        $file = $row->documents->firstWhere('uuid', $document) ?? abort(404);
        $this->audit->record('verification.document_viewed', 'verification', ['type' => 'verification_request', 'uuid' => (string) $row->uuid],
            after: ['document' => $file->uuid, 'kind' => $file->kind->value]);

        return $this->verification->response($file);
    }

    /** POST /api/v1/admin/verification/{request}/approve {note?, enrollment_number?, bar_council?} */
    public function approve(Request $request, string $verification): JsonResponse
    {
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:1000'],
            'enrollment_number' => ['nullable', 'string', 'max:50'],
            'bar_council' => ['nullable', 'string', 'max:120'],
        ]);
        $row = $this->verification->approve($this->find($verification), $request->user(), $data['note'] ?? null,
            $data['enrollment_number'] ?? null, $data['bar_council'] ?? null);

        return ApiResponse::success($this->payloads->verificationRequest($this->find($row->uuid), admin: true), __('admin_people.messages.verification_approved'));
    }

    /** POST /api/v1/admin/verification/{request}/reject {reason} — the reason is shown to the advocate. */
    public function reject(Request $request, string $verification): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $row = $this->verification->reject($this->find($verification), $request->user(), trim($data['reason']));

        return ApiResponse::success($this->payloads->verificationRequest($this->find($row->uuid), admin: true), __('admin_people.messages.verification_rejected'));
    }

    /** POST /api/v1/admin/verification/{request}/request-info {message} — shown to the advocate, who adds documents. */
    public function requestInfo(Request $request, string $verification): JsonResponse
    {
        $data = $request->validate(['message' => ['required', 'string', 'min:3', 'max:1000']]);
        $row = $this->verification->requestInfo($this->find($verification), $request->user(), trim($data['message']));

        return ApiResponse::success($this->payloads->verificationRequest($this->find($row->uuid), admin: true), __('admin_people.messages.verification_info_requested'));
    }

    /** POST /api/v1/admin/advocates/{user}/require-reverification {reason} — a verified advocate goes back to unverified. */
    public function requireReverification(Request $request, string $user): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $advocate = $this->accounts->find($user, PlatformRole::Advocate);
        $this->verification->requireReverification($advocate, $request->user(), trim($data['reason']));

        return ApiResponse::success(['verification_status' => 'unverified', 'method' => 'manual'], __('admin_people.messages.reverification_required'));
    }

    private function find(string $uuid): AdvocateVerificationRequest
    {
        return AdvocateVerificationRequest::query()->with(['user.advocateProfile', 'decider', 'documents'])->where('uuid', $uuid)->firstOrFail();
    }
}
