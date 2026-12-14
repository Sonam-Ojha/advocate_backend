<?php

namespace App\Http\Controllers\Api\V1\Admin\People;

use App\Enums\DeletionRequestStatus;
use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Models\AccountDeletionRequest;
use App\Models\User;
use App\Services\Admin\AdminAudit;
use App\Services\People\AccountDeletions;
use App\Services\People\AccountStatus;
use App\Services\People\PeopleDirectory;
use App\Services\People\PeoplePayloads;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Shared admin actions on advocate and client accounts (Phase 16, group A): suspend, restore, sign out everywhere, internal
 * notes, bulk actions, CSV export and deletion requests. Subclasses name the role and the permission module. Account-level
 * data only (D7); every action is audited by AccountStatus / AccountDeletions with its reason.
 */
abstract class PeopleAdminController extends Controller
{
    public function __construct(
        protected readonly PeopleDirectory $directory,
        protected readonly PeoplePayloads $payloads,
        protected readonly AccountStatus $accounts,
        protected readonly AccountDeletions $deletions,
        protected readonly AdminAudit $audit,
    ) {}

    abstract protected function role(): PlatformRole;

    /** Permission module: `advocates` or `clients`. */
    abstract protected function module(): string;

    /** @return array<string, mixed> */
    abstract protected function filterRules(): array;

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<User>
     */
    abstract protected function query(array $filters): Builder;

    /** @return list<string> */
    abstract protected function exportHeader(): array;

    /**
     * @param  iterable<User>  $users
     * @return iterable<list<mixed>>
     */
    abstract protected function exportRows(iterable $users): iterable;

    /** POST …/{user}/suspend {reason} */
    public function suspend(Request $request, string $user): JsonResponse
    {
        $reason = $this->reason($request);
        $target = $this->accounts->find($user, $this->role());
        $this->accounts->suspend($target, $reason, $request->user(), $this->module());

        return ApiResponse::success($this->payloads->account($target->fresh()), __('admin_people.messages.suspended'));
    }

    /** POST …/{user}/restore {reason} */
    public function restore(Request $request, string $user): JsonResponse
    {
        $reason = $this->reason($request);
        $target = $this->accounts->find($user, $this->role());
        $this->accounts->restore($target, $reason, $request->user(), $this->module());

        return ApiResponse::success($this->payloads->account($target->fresh()), __('admin_people.messages.restored'));
    }

    /** POST …/{user}/revoke-sessions {reason} */
    public function revokeSessions(Request $request, string $user): JsonResponse
    {
        $reason = $this->reason($request);
        $target = $this->accounts->find($user, $this->role());
        $this->accounts->revokeSessions($target, $reason, $request->user(), $this->module());

        return ApiResponse::success(null, __('admin_people.messages.sessions_revoked'));
    }

    /** POST …/{user}/notes {body} — internal; never shown to the account holder. */
    public function storeNote(Request $request, string $user): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'min:2', 'max:2000']]);
        $target = $this->accounts->find($user, $this->role());
        $note = $this->accounts->addNote($target, trim($data['body']), $request->user(), $this->module());

        return ApiResponse::success($this->payloads->note($note), __('admin_people.messages.note_added'), 201);
    }

    /** POST …/bulk {action: suspend|restore|revoke_sessions, users: [uuid ≤ 100], reason} — one audit entry per account. */
    public function bulk(Request $request): JsonResponse
    {
        $max = (int) config('legalworkspace.people.bulk_max', 100);
        $data = $request->validate([
            'action' => ['required', Rule::in(['suspend', 'restore', 'revoke_sessions'])],
            'users' => ['required', 'array', 'min:1', "max:{$max}"],
            'users.*' => ['required', 'uuid', 'distinct'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);
        $actor = $request->user();
        $found = User::query()->role($this->role()->value)->whereIn('uuid', $data['users'])->get()->keyBy('uuid');
        $results = [];
        foreach ($data['users'] as $uuid) {
            $target = $found->get($uuid);
            if ($target === null) {
                $results[] = ['uuid' => $uuid, 'result' => 'skipped', 'code' => 'not_found'];

                continue;
            }
            try {
                match ($data['action']) {
                    'suspend' => $this->accounts->suspend($target, $data['reason'], $actor, $this->module()),
                    'restore' => $this->accounts->restore($target, $data['reason'], $actor, $this->module()),
                    'revoke_sessions' => $this->accounts->revokeSessions($target, $data['reason'], $actor, $this->module()),
                };
                $results[] = ['uuid' => $uuid, 'result' => 'done', 'code' => null];
            } catch (HttpResponseException $e) {
                $results[] = ['uuid' => $uuid, 'result' => 'skipped', 'code' => (string) (json_decode((string) $e->getResponse()->getContent(), true)['code'] ?? 'refused')];
            }
        }
        $done = count(array_filter($results, fn ($r) => $r['result'] === 'done'));
        if ($done === 0) {
            // Nothing changed: no per-account entry was written, so record the attempt itself.
            $this->audit->record("{$this->module()}.bulk_{$data['action']}", $this->module(), [], null, ['requested' => count($data['users']), 'done' => 0],
                $data['reason'], 'refused');
        }

        return ApiResponse::success(['results' => $results, 'done' => $done, 'skipped' => count($results) - $done],
            __('admin_people.messages.bulk_done', ['done' => $done, 'total' => count($results)]));
    }

    /** GET …/export — CSV of the filtered list (no practice data), audited with the filters and row count. */
    public function export(Request $request): StreamedResponse
    {
        $filters = $request->validate($this->filterRules());
        $limit = (int) config('legalworkspace.admin.export_max_rows', 10000);
        $query = $this->query($filters)->limit($limit);
        $rows = (clone $query)->count();
        $this->audit->record("{$this->module()}.export", $this->module(), [], null, ['filters' => $filters, 'rows' => min($rows, $limit)]);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $this->exportHeader());
            foreach ($query->get()->chunk(500) as $chunk) {
                foreach ($this->exportRows($chunk) as $row) {
                    fputcsv($out, array_map([$this, 'cell'], $row));
                }
            }
            fclose($out);
        }, $this->module().'-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /** GET …/deletion-requests?status= — deletion requests of this role. */
    public function deletionRequests(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', Rule::enum(DeletionRequestStatus::class)]]);
        $base = AccountDeletionRequest::query()->where('role', $this->role()->value);
        $page = (clone $base)->with(['user', 'decider'])
            ->when($data['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")->orderByDesc('id')
            ->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (AccountDeletionRequest $r) => $this->payloads->deletionRequest($r, admin: true)),
            'counts' => (clone $base)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status')->map(fn ($n) => (int) $n),
        ]);
    }

    /** POST …/deletion-requests/{request}/approve {response?} — deactivates the account; no data is erased. */
    public function approveDeletion(Request $request, string $deletion): JsonResponse
    {
        $data = $request->validate(['response' => ['nullable', 'string', 'max:1000']]);
        $row = $this->deletion($deletion);
        $this->deletions->approve($row, $request->user(), $data['response'] ?? null, $this->module());

        return ApiResponse::success($this->payloads->deletionRequest($row->fresh(['user', 'decider']), admin: true), __('admin_people.messages.deletion_approved'));
    }

    /** POST …/deletion-requests/{request}/decline {response} — the response is shown to the account holder. */
    public function declineDeletion(Request $request, string $deletion): JsonResponse
    {
        $data = $request->validate(['response' => ['required', 'string', 'min:3', 'max:1000']]);
        $row = $this->deletion($deletion);
        $this->deletions->decline($row, $request->user(), $data['response'], $this->module());

        return ApiResponse::success($this->payloads->deletionRequest($row->fresh(['user', 'decider']), admin: true), __('admin_people.messages.deletion_declined'));
    }

    /** Spreadsheet formula injection guard (same rule as the audit export). */
    public function cell(mixed $value): string
    {
        $text = is_bool($value) ? ($value ? 'yes' : 'no') : (string) ($value ?? '');

        return $text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$text : $text;
    }

    /**
     * Common parts of the detail page.
     *
     * @return array<string, mixed>
     */
    protected function detailCommon(User $user): array
    {
        $deletion = $this->deletions->latest($user);

        return [
            'account' => $this->payloads->account($user),
            'has_admin_access' => $this->accounts->isAdmin($user),
            'sign_in_events' => $this->payloads->signInEvents($user),
            'moderation' => $this->payloads->moderation($user),
            'notes' => $this->payloads->notes($user),
            'audit' => $this->payloads->auditEntries($user),
            'deletion_request' => $deletion === null ? null : $this->payloads->deletionRequest($deletion),
        ];
    }

    /** Viewing an account's sign-in history is itself audited (SUPER_ADMIN_REQUIREMENTS §8). */
    protected function recordViewed(User $user): void
    {
        $this->audit->record("{$this->module()}.viewed", $this->module(), $this->accounts->target($user, $this->module()));
    }

    protected function reason(Request $request): string
    {
        return trim((string) $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']])['reason']);
    }

    private function deletion(string $uuid): AccountDeletionRequest
    {
        return AccountDeletionRequest::query()->with('user')->where('role', $this->role()->value)->where('uuid', $uuid)->firstOrFail();
    }
}
