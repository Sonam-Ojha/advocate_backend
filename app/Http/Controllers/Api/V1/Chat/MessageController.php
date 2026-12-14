<?php

namespace App\Http\Controllers\Api\V1\Chat;

use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Rules\ChatFile;
use App\Services\Messaging\ChatPayloads;
use App\Services\Messaging\ConversationAccess;
use App\Services\Messaging\MessageFiles;
use App\Services\Messaging\Messages;
use App\Support\Api\ApiResponse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Messages (Phase 14): pages (older with `before`, newer with `after` for catching up after a
 * reconnect), sending (idempotent `client_message_id`), edit, delete, reactions, forward, pin,
 * protected attachments and search.
 */
class MessageController extends Controller
{
    public function __construct(
        private readonly ConversationAccess $access,
        private readonly Messages $messages,
        private readonly ChatPayloads $payloads,
        private readonly MessageFiles $files,
    ) {}

    public function index(Request $request, string $conversation): JsonResponse
    {
        $data = $request->validate([
            'before' => ['nullable', 'uuid'],
            'after' => ['nullable', 'uuid'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $me = $request->user();
        [$model] = $this->access->find($me, $conversation);
        $limit = (int) ($data['limit'] ?? 30);
        $items = $this->messages->page($model, $data['before'] ?? null, $data['after'] ?? null, $limit);
        $receipts = $this->messages->receipts($model, $me);

        return ApiResponse::success([
            'items' => $items->map(fn (Message $m) => $this->payloads->message($m, $me, $receipts))->values(),
            'has_more' => $items->count() === $limit,
            'receipts' => $receipts === ['read' => null, 'delivered' => null] ? null : [
                'read' => $receipts['read'] !== null ? Message::query()->whereKey($receipts['read'])->value('uuid') : null,
                'delivered' => $receipts['delivered'] ? Message::query()->whereKey($receipts['delivered'])->value('uuid') : null,
            ],
        ]);
    }

    public function store(Request $request, string $conversation): JsonResponse
    {
        $max = (int) config('legalworkspace.messaging.max_files');
        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:'.(int) config('legalworkspace.messaging.max_length')],
            'client_message_id' => ['nullable', 'uuid'],
            'reply_to' => ['nullable', 'uuid'],
            'announcement' => ['nullable', 'boolean'],
            'voice' => ['nullable', 'boolean'],
            'duration' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'files' => ['nullable', 'array', 'max:'.$max],
            'files.*' => [new ChatFile($request->boolean('voice') ? 'audio' : 'any')],
        ]);
        $me = $request->user();
        [$model, $member] = $this->access->find($me, $conversation);
        $uploads = $request->file('files', []);
        if ($request->boolean('voice') && count($uploads) !== 1) {
            return ApiResponse::error(__('chat.errors.voice_one_file'), 'voice_one_file', 422);
        }
        [$message, $created] = $this->messages->send($me, $model, $member, $data, $uploads);

        return ApiResponse::success($this->payloads->message($message, $me, $this->messages->receipts($model, $me)), status: $created ? 201 : 200);
    }

    public function update(Request $request, string $message): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:'.(int) config('legalworkspace.messaging.max_length')]]);
        $me = $request->user();
        [$model, $conversation] = $this->access->findMessage($me, $message);
        $model = $this->messages->edit($me, $model, $conversation, $data['body']);

        return ApiResponse::success($this->payloads->message($model, $me));
    }

    public function destroy(Request $request, string $message): JsonResponse
    {
        $me = $request->user();
        [$model, $conversation, $member] = $this->access->findMessage($me, $message);
        $this->messages->delete($me, $model, $conversation, $member);

        return ApiResponse::success(null);
    }

    public function react(Request $request, string $message): JsonResponse
    {
        $data = $request->validate(['emoji' => ['required', 'string', Rule::in(config('legalworkspace.messaging.reactions'))]]);
        $me = $request->user();
        [$model, $conversation] = $this->access->findMessage($me, $message);

        return ApiResponse::success($this->payloads->message($this->messages->react($me, $model, $conversation, $data['emoji']), $me));
    }

    public function unreact(Request $request, string $message): JsonResponse
    {
        $me = $request->user();
        [$model, $conversation] = $this->access->findMessage($me, $message);

        return ApiResponse::success($this->payloads->message($this->messages->react($me, $model, $conversation, null), $me));
    }

    public function forward(Request $request, string $message): JsonResponse
    {
        $data = $request->validate([
            'conversations' => ['required', 'array', 'min:1', 'max:'.(int) config('legalworkspace.messaging.forward_max')],
            'conversations.*' => ['uuid'],
        ]);
        $me = $request->user();
        [$model, $conversation] = $this->access->findMessage($me, $message);
        $created = $this->messages->forward($me, $model, $conversation, $data['conversations']);

        return ApiResponse::success(['count' => count($created)], status: 201);
    }

    public function pin(Request $request, string $message): JsonResponse
    {
        $me = $request->user();
        [$model, $conversation, $member] = $this->access->findMessage($me, $message);

        return ApiResponse::success($this->payloads->message($this->messages->pin($me, $model, $conversation, $member, true), $me));
    }

    public function unpin(Request $request, string $message): JsonResponse
    {
        $me = $request->user();
        [$model, $conversation, $member] = $this->access->findMessage($me, $message);

        return ApiResponse::success($this->payloads->message($this->messages->pin($me, $model, $conversation, $member, false), $me));
    }

    /** A protected file: streamed only to members of its conversation. */
    public function attachment(Request $request, string $attachment): StreamedResponse
    {
        $file = MessageAttachment::query()->where('uuid', $attachment)->first();
        if ($file === null || $file->message === null || $file->message->isDeleted()) {
            throw (new ModelNotFoundException)->setModel(MessageAttachment::class);
        }
        $this->access->find($request->user(), $file->conversation->uuid);

        return $this->files->response($file->disk, $file->path, $file->mime_type, $file->original_name, ! $request->boolean('download'));
    }

    public function search(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);
        $me = $request->user();

        return ApiResponse::success(['items' => $this->messages->search($me, $data['q'])->map(fn (Message $m) => [
            'message' => $this->payloads->preview($m, $me),
            'conversation' => [
                'uuid' => $m->conversation->uuid,
                'type' => $m->conversation->type->value,
                'title' => $m->conversation->isGroup() ? $m->conversation->name : ($m->conversation->legalCase?->title ?? $m->sender?->name),
            ],
        ])->values()]);
    }
}
