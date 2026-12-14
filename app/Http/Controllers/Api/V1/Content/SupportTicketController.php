<?php

namespace App\Http\Controllers\Api\V1\Content;

use App\Enums\SupportTicketCategory;
use App\Enums\SupportTicketStatus;
use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Models\SupportTicketAttachment;
use App\Rules\SupportFile;
use App\Services\SupportTickets\SupportTicketFiles;
use App\Services\SupportTickets\SupportTicketPayloads;
use App\Services\SupportTickets\SupportTickets;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\UploadLimits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * My support tickets (Phase 16, group C; advocates and clients, web and app). Only the requester's own tickets and files
 * (anything else is a 404); internal notes are never loaded here.
 */
class SupportTicketController extends Controller
{
    public function __construct(
        private readonly SupportTickets $tickets,
        private readonly SupportTicketPayloads $payloads,
        private readonly SupportTicketFiles $files,
    ) {}

    /** GET /api/v1/support/tickets — filter: status. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(SupportTicketStatus::values())]]);
        $page = $this->tickets->ownedBy($request->user())
            ->when($data['status'] ?? null, fn (Builder $q, $v) => $q->where('status', $v))
            ->orderByDesc('last_activity_at')->orderByDesc('id')
            ->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (SupportTicket $t) => $this->payloads->summaryForUser($t)),
            'options' => $this->options(),
        ]);
    }

    /** GET /api/v1/support/options — categories and limits for the form. */
    public function meta(): JsonResponse
    {
        return ApiResponse::success($this->options());
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        $config = config('legalworkspace.content.support');

        return [
            'categories' => SupportTicketCategory::values(),
            'statuses' => SupportTicketStatus::values(),
            'max_files' => (int) $config['max_files'],
            'max_upload_mb' => UploadLimits::mb('support'),
            'file_types' => array_keys((array) $config['types']),
            'reopen_days' => (int) $config['reopen_days'],
        ];
    }

    /** POST /api/v1/support/tickets {category, subject, message, files[]?} (multipart) */
    public function store(Request $request): JsonResponse
    {
        $config = config('legalworkspace.content.support');
        $data = $request->validate([
            'category' => ['required', Rule::in(SupportTicketCategory::values())],
            'subject' => ['required', 'string', 'min:3', 'max:'.(int) $config['max_subject']],
            'message' => ['required', 'string', 'min:3', 'max:'.(int) $config['max_message']],
            'files' => ['sometimes', 'array', 'max:'.(int) $config['max_files']],
            'files.*' => [new SupportFile],
        ]);
        $ticket = $this->tickets->create($request->user(), $data, $request->file('files', []));

        return ApiResponse::success($this->detail($ticket), __('support.messages.created'), 201);
    }

    /** GET /api/v1/support/tickets/{ticket} */
    public function show(Request $request, string $ticket): JsonResponse
    {
        return ApiResponse::success($this->detail($this->tickets->findForUser($request->user(), $ticket)));
    }

    /** POST /api/v1/support/tickets/{ticket}/replies {message, files[]?} — while the ticket is not resolved or closed. */
    public function reply(Request $request, string $ticket): JsonResponse
    {
        $ticket = $this->tickets->findForUser($request->user(), $ticket);
        $config = config('legalworkspace.content.support');
        $data = $request->validate([
            'message' => ['required', 'string', 'min:1', 'max:'.(int) $config['max_message']],
            'files' => ['sometimes', 'array', 'max:'.(int) $config['max_files']],
            'files.*' => [new SupportFile],
        ]);
        if ($ticket->status->isFinished()) {
            return ApiResponse::error(__('support.errors.finished'), 'ticket_finished', 409);
        }
        $this->tickets->userReply($ticket, $request->user(), $data['message'], $request->file('files', []));

        return ApiResponse::success($this->detail($ticket), __('support.messages.replied'), 201);
    }

    /** POST /api/v1/support/tickets/{ticket}/reopen {message?} — within `reopen_days` of the resolution. */
    public function reopen(Request $request, string $ticket): JsonResponse
    {
        $ticket = $this->tickets->findForUser($request->user(), $ticket);
        $data = $request->validate(['message' => ['nullable', 'string', 'max:'.(int) config('legalworkspace.content.support.max_message')]]);
        if (! $ticket->status->isFinished()) {
            return ApiResponse::error(__('support.errors.not_finished'), 'ticket_not_finished', 409);
        }
        if (! $this->tickets->canReopen($ticket)) {
            return ApiResponse::error(__('support.errors.reopen_expired', ['days' => (int) config('legalworkspace.content.support.reopen_days')]), 'ticket_reopen_expired', 409);
        }
        $this->tickets->reopenByUser($ticket, $request->user(), $data['message'] ?? null);

        return ApiResponse::success($this->detail($ticket), __('support.messages.reopened'));
    }

    /** POST /api/v1/support/tickets/{ticket}/rating {score: 1-5, comment?} — once, after resolution. */
    public function rate(Request $request, string $ticket): JsonResponse
    {
        $ticket = $this->tickets->findForUser($request->user(), $ticket);
        $data = $request->validate([
            'score' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        if (! $ticket->status->isFinished()) {
            return ApiResponse::error(__('support.errors.not_finished'), 'ticket_not_finished', 409);
        }
        if ($ticket->rated_at !== null) {
            return ApiResponse::error(__('support.errors.already_rated'), 'ticket_already_rated', 409);
        }
        $this->tickets->rate($ticket, $request->user(), (int) $data['score'], $data['comment'] ?? null);

        return ApiResponse::success($this->detail($ticket), __('support.messages.rated'));
    }

    /** GET /api/v1/support/attachments/{attachment}?inline=1 — a file of one of my tickets. */
    public function attachment(Request $request, string $attachment): StreamedResponse
    {
        $file = SupportTicketAttachment::query()->where('uuid', $attachment)
            ->whereHas('ticket', fn (Builder $q) => $q->where('user_id', $request->user()->id))
            ->firstOrFail();

        return $this->files->response($file, $request->boolean('inline'));
    }

    /** @return array<string, mixed> */
    private function detail(SupportTicket $ticket): array
    {
        $ticket->load(['messages' => fn ($q) => $q->where('is_internal', false)->with('attachments')]);

        return $this->payloads->detailForUser($ticket);
    }
}
