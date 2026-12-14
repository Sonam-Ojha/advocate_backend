<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\SupportPriority;
use App\Enums\SupportTicketCategory;
use App\Enums\SupportTicketStatus;
use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Models\SupportTicketAttachment;
use App\Models\User;
use App\Services\Admin\AdminAudit;
use App\Services\SupportTickets\SupportStatistics;
use App\Services\SupportTickets\SupportTicketFiles;
use App\Services\SupportTickets\SupportTicketPayloads;
use App\Services\SupportTickets\SupportTickets;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Support tickets in the Super Admin console (Phase 16, group C): queue with filters, detail with internal notes and history,
 * replies, internal notes, assignment / transfer, priority, status, response-time statistics. Reads need `support.view`,
 * actions `support.edit`. Audit entries carry uuids and labels only, never message text.
 */
class SupportTicketAdminController extends Controller
{
    public function __construct(
        private readonly SupportTickets $tickets,
        private readonly SupportTicketPayloads $payloads,
        private readonly SupportTicketFiles $files,
        private readonly SupportStatistics $statistics,
        private readonly AdminAudit $audit,
    ) {}

    /** GET /api/v1/admin/support/tickets — status, priority, category, assignee, unassigned, search (number, subject, email). */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([...SupportTicketStatus::values(), 'unfinished'])],
            'priority' => ['nullable', Rule::in(SupportPriority::values())],
            'category' => ['nullable', Rule::in(SupportTicketCategory::values())],
            'assignee' => ['nullable', 'uuid'],
            'unassigned' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim((string) ($data['search'] ?? ''));
        $page = SupportTicket::query()->with(['requester', 'assignee'])
            ->when($data['status'] ?? null, fn (Builder $q, $v) => $v === 'unfinished'
                ? $q->whereIn('status', array_map(fn ($s) => $s->value, SupportTicketStatus::unfinished()))
                : $q->where('status', $v))
            ->when($data['priority'] ?? null, fn (Builder $q, $v) => $q->where('priority', $v))
            ->when($data['category'] ?? null, fn (Builder $q, $v) => $q->where('category', $v))
            ->when($data['assignee'] ?? null, fn (Builder $q, $v) => $q->whereHas('assignee', fn (Builder $a) => $a->where('uuid', $v)))
            ->when($request->boolean('unassigned'), fn (Builder $q) => $q->whereNull('assigned_to'))
            ->when($search !== '', fn (Builder $q) => $q->where(function (Builder $w) use ($search) {
                Like::any($w, ['number', 'subject'], $search);
                $w->orWhereHas('requester', fn (Builder $u) => Like::any($u, ['email'], $search));
            }))
            ->orderByDesc('last_activity_at')->orderByDesc('id')
            ->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (SupportTicket $t) => $this->payloads->summaryForAdmin($t)),
            'options' => $this->optionsPayload(),
        ]);
    }

    /** GET /api/v1/admin/support/options — categories, statuses, priorities, assignable admins. */
    public function options(): JsonResponse
    {
        return ApiResponse::success($this->optionsPayload());
    }

    /** GET /api/v1/admin/support/tickets/{ticket} */
    public function show(string $ticket): JsonResponse
    {
        return ApiResponse::success($this->detail($this->find($ticket)));
    }

    /** POST /api/v1/admin/support/tickets/{ticket}/replies {message, waiting_for_user?} */
    public function reply(Request $request, string $ticket): JsonResponse
    {
        $ticket = $this->find($ticket);
        $data = $request->validate([
            'message' => ['required', 'string', 'min:1', 'max:'.(int) config('legalworkspace.content.support.max_message')],
            'waiting_for_user' => ['sometimes', 'boolean'],
        ]);
        $before = $ticket->status->value;
        $message = $this->tickets->adminReply($ticket, $request->user(), $data['message'], (bool) ($data['waiting_for_user'] ?? false));
        $this->audit->record('support.reply', 'support', $this->target($ticket), ['status' => $before],
            ['status' => $ticket->status->value, 'message' => $message->uuid]);

        return ApiResponse::success($this->detail($ticket), __('support.messages.replied'), 201);
    }

    /** POST /api/v1/admin/support/tickets/{ticket}/notes {note} — internal, never shown to the requester. */
    public function note(Request $request, string $ticket): JsonResponse
    {
        $ticket = $this->find($ticket);
        $data = $request->validate(['note' => ['required', 'string', 'min:1', 'max:'.(int) config('legalworkspace.content.support.max_message')]]);
        $message = $this->tickets->note($ticket, $request->user(), $data['note']);
        $this->audit->record('support.note', 'support', $this->target($ticket), null, ['note' => $message->uuid]);

        return ApiResponse::success($this->detail($ticket), __('support.messages.note_added'), 201);
    }

    /** POST /api/v1/admin/support/tickets/{ticket}/assign {assignee: uuid|null} — an active admin who holds support.edit. */
    public function assign(Request $request, string $ticket): JsonResponse
    {
        $ticket = $this->find($ticket);
        $data = $request->validate(['assignee' => ['present', 'nullable', 'uuid']]);
        $assignee = null;
        if ($data['assignee'] !== null) {
            $assignee = User::query()->where('uuid', $data['assignee'])->first();
            if ($assignee === null || ! $this->tickets->canBeAssigned($assignee)) {
                throw ValidationException::withMessages(['assignee' => [__('support.errors.assignee_invalid')]]);
            }
        }
        $before = $ticket->assignee?->uuid;
        $this->tickets->assign($ticket, $assignee, $request->user());
        $this->audit->record('support.assign', 'support', $this->target($ticket), ['assignee' => $before], ['assignee' => $assignee?->uuid, 'status' => $ticket->status->value]);

        return ApiResponse::success($this->detail($ticket), __('support.messages.assigned'));
    }

    /** PATCH /api/v1/admin/support/tickets/{ticket}/priority {priority} */
    public function priority(Request $request, string $ticket): JsonResponse
    {
        $ticket = $this->find($ticket);
        $data = $request->validate(['priority' => ['required', Rule::in(SupportPriority::values())]]);
        $before = $ticket->priority->value;
        $this->tickets->setPriority($ticket, SupportPriority::from($data['priority']), $request->user());
        $this->audit->record('support.priority', 'support', $this->target($ticket), ['priority' => $before], ['priority' => $ticket->priority->value]);

        return ApiResponse::success($this->detail($ticket), __('support.messages.updated'));
    }

    /** POST /api/v1/admin/support/tickets/{ticket}/status {status: open|in_progress|waiting_for_user|resolved|closed, reason?} */
    public function status(Request $request, string $ticket): JsonResponse
    {
        $ticket = $this->find($ticket);
        $data = $request->validate([
            'status' => ['required', Rule::in(array_values(array_diff(SupportTicketStatus::values(), [SupportTicketStatus::Assigned->value])))],
            'reason' => ['nullable', 'string', 'min:3', 'max:1000'],
        ]);
        $before = $ticket->status->value;
        $this->tickets->setStatus($ticket, SupportTicketStatus::from($data['status']), $request->user(), $data['reason'] ?? null);
        $this->audit->record('support.status', 'support', $this->target($ticket), ['status' => $before], ['status' => $ticket->status->value], $data['reason'] ?? null);

        return ApiResponse::success($this->detail($ticket), __('support.messages.updated'));
    }

    /** GET /api/v1/admin/support/statistics?from=Y-m-d&to=Y-m-d — default: the last 30 days (platform time zone). */
    public function statistics(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $tz = (string) config('legalworkspace.admin.timezone', 'Asia/Kolkata');
        $to = isset($data['to']) ? Carbon::parse($data['to'], $tz)->endOfDay() : Carbon::now($tz)->endOfDay();
        $from = isset($data['from']) ? Carbon::parse($data['from'], $tz)->startOfDay() : $to->copy()->subDays(29)->startOfDay();
        if ($from->diffInDays($to) > 366) {
            throw ValidationException::withMessages(['from' => [__('support.errors.range_too_long')]]);
        }

        return ApiResponse::success([...$this->statistics->between($from, $to), 'timezone' => $tz]);
    }

    /** GET /api/v1/admin/support/attachments/{attachment}?inline=1 */
    public function attachment(Request $request, string $attachment): StreamedResponse
    {
        $file = SupportTicketAttachment::query()->where('uuid', $attachment)->firstOrFail();

        return $this->files->response($file, $request->boolean('inline'));
    }

    private function find(string $uuid): SupportTicket
    {
        return SupportTicket::query()->with(['requester', 'assignee'])->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function detail(SupportTicket $ticket): array
    {
        $ticket->load(['requester', 'assignee', 'messages.author', 'messages.attachments', 'events.actor']);

        return $this->payloads->detailForAdmin($ticket);
    }

    /** @return array{type: string, uuid: string} */
    private function target(SupportTicket $ticket): array
    {
        return ['type' => 'support_ticket', 'uuid' => (string) $ticket->uuid];
    }

    /** @return array<string, mixed> */
    private function optionsPayload(): array
    {
        return [
            'categories' => SupportTicketCategory::values(),
            'statuses' => SupportTicketStatus::values(),
            'priorities' => SupportPriority::values(),
            'assignees' => $this->tickets->assignableAdmins()->map(fn (User $u) => ['uuid' => $u->uuid, 'name' => $u->name])->all(),
        ];
    }
}
