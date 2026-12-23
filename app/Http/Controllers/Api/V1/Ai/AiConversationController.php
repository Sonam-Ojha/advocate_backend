<?php

namespace App\Http\Controllers\Api\V1\Ai;

use App\Enums\AiAction;
use App\Enums\AiConversationKind;
use App\Http\Controllers\Controller;
use App\Models\AiConversation;
use App\Models\User;
use App\Services\Ai\AiChat;
use App\Services\Ai\AiPrompts;
use App\Services\Ai\AiTurn;
use App\Services\Documents\DocumentAccess;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Personal AI conversations and their history (Phase 09), with case and
 * document conversations and streaming (Phase 10, docs/LEGAL_AI.md). A user
 * sees only their own conversations; a case / document conversation opens
 * only while the user can still open that case / document in the selected
 * practice (X-Practice), otherwise 404. Super Admins see usage counts, never
 * the text.
 */
class AiConversationController extends Controller
{
    public function __construct(
        private readonly AiChat $chat,
        private readonly PracticeAccess $practice,
        private readonly DocumentAccess $documents,
    ) {}

    /** GET /api/v1/ai/conversations?search=&kind=&case=&document=&page= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['nullable', Rule::enum(AiConversationKind::class)],
            'case' => ['nullable', 'uuid'],
            'document' => ['nullable', 'uuid'],
        ]);
        $user = $request->user();
        $context = $this->practice->contextOrNull($user);
        $search = trim((string) $request->query('search', ''));

        $page = AiConversation::query()
            ->with(AiPayloads::RELATIONS)
            ->where('user_id', $user->id)
            ->where(fn (Builder $q) => $this->visible($q, $context))
            ->when($data['kind'] ?? null, fn ($q, $kind) => $q->where('kind', $kind))
            ->when($data['case'] ?? null, fn ($q, $uuid) => $q->whereHas('legalCase', fn ($c) => $c->where('uuid', $uuid)))
            ->when($data['document'] ?? null, fn ($q, $uuid) => $q->whereHas('document', fn ($d) => $d->where('uuid', $uuid)))
            ->when($search !== '', fn ($q) => $q->where('title', 'like', '%'.addcslashes($search, '%_\\').'%'))
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (AiConversation $c) => AiPayloads::conversation($c)));
    }

    /**
     * POST /api/v1/ai/conversations {content?, language?, kind?, case?, document?, action?, params?}
     * Starts a conversation with its first question or task (streamed with
     * Accept: text/event-stream).
     */
    public function store(Request $request): Response
    {
        $data = $request->validate([
            ...$this->turnRules(),
            'language' => ['nullable', Rule::in(AiPrompts::LANGUAGES)],
            'kind' => ['nullable', Rule::enum(AiConversationKind::class)],
            'case' => ['nullable', 'required_if:kind,case', 'uuid'],
            'document' => ['nullable', 'required_if:kind,document', 'uuid'],
        ]);
        $user = $request->user();
        $kind = AiConversationKind::tryFrom((string) ($data['kind'] ?? '')) ?? AiConversationKind::General;
        $action = AiAction::tryFrom((string) ($data['action'] ?? ''));
        $params = $this->params($data, $action);
        // Unless a language is chosen, the answer follows the language of each question.
        $language = $data['language'] ?? AiPrompts::AUTO;

        $attributes = ['kind' => $kind];
        $context = null;
        if ($kind === AiConversationKind::Case) {
            $context = $this->practice->context($user);
            $case = $this->practice->findCase($context, $data['case']);
            $attributes += ['organization_id' => $context->organization->id, 'case_id' => $case->id];
        } elseif ($kind === AiConversationKind::Document) {
            $context = $this->practice->context($user);
            $document = $this->documents->find($context, $data['document']);
            $attributes += ['organization_id' => $context->organization->id, 'case_id' => $document->case_id, 'document_id' => $document->id];
        }

        $conversation = AiConversation::query()->create([
            'user_id' => $user->id,
            'title' => $this->title($data['content'] ?? null, $action, $params, $language === AiPrompts::AUTO ? AiPrompts::resolve($user->preferred_locale ?: app()->getLocale()) : $language),
            'language' => $language,
            'message_count' => 0,
            ...$attributes,
        ]);

        try {
            $turn = $this->chat->prepare($user, $conversation, $data['content'] ?? null, $action, $params, $context);
        } catch (Throwable $e) {
            // Nothing was stored for a refused turn (limits, consent, unavailable, no text).
            if (! $conversation->messages()->exists()) {
                $conversation->delete();
            }
            throw $e;
        }

        return $this->respond($request, $turn, 201);
    }

    /** GET /api/v1/ai/conversations/{conversation} */
    public function show(Request $request, string $conversation): JsonResponse
    {
        [$model] = $this->find($request, $conversation);
        $messages = $model->messages()->orderBy('id')->limit(500)->get();

        return ApiResponse::success([
            'conversation' => AiPayloads::conversation($model),
            'messages' => $messages->map(fn ($m) => AiPayloads::message($m))->all(),
        ]);
    }

    /** PATCH /api/v1/ai/conversations/{conversation} {title?, language?} */
    public function update(Request $request, string $conversation): JsonResponse
    {
        [$model] = $this->find($request, $conversation);
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:120'],
            'language' => ['sometimes', 'required', Rule::in(AiPrompts::LANGUAGES)],
        ]);
        $model->fill(array_map(fn ($v) => is_string($v) ? trim($v) : $v, $data))->save();

        return ApiResponse::success(AiPayloads::conversation($model), __('ai.conversation_saved'));
    }

    /** DELETE /api/v1/ai/conversations/{conversation} — usage records stay (without text). */
    public function destroy(Request $request, string $conversation): JsonResponse
    {
        [$model] = $this->find($request, $conversation);
        $model->delete();

        return ApiResponse::success(null, __('ai.conversation_deleted'));
    }

    /** POST /api/v1/ai/conversations/{conversation}/messages {content?, action?, params?} */
    public function message(Request $request, string $conversation): Response
    {
        [$model, $context] = $this->find($request, $conversation);
        $data = $request->validate($this->turnRules());
        $action = AiAction::tryFrom((string) ($data['action'] ?? ''));
        $turn = $this->chat->prepare($request->user(), $model, $data['content'] ?? null, $action, $this->params($data, $action), $context);

        return $this->respond($request, $turn, 201);
    }

    /**
     * JSON {conversation, messages: [user, assistant]}, or server-sent events
     * (start, sources, delta…, done) when the client accepts text/event-stream.
     */
    private function respond(Request $request, AiTurn $turn, int $status): Response
    {
        if (! $request->attributes->get('accepts_event_stream')) {
            $result = $this->chat->run($turn);

            return ApiResponse::success([
                'conversation' => AiPayloads::conversation($turn->conversation->refresh()->load(AiPayloads::RELATIONS)),
                'messages' => [AiPayloads::message($result['user']), AiPayloads::message($result['assistant'])],
            ], null, $status);
        }

        $testing = app()->runningUnitTests();

        return new StreamedResponse(function () use ($turn, $testing) {
            ignore_user_abort(true); // the answer is stored even if the client goes away
            if (! $testing) {
                @set_time_limit(0);
                while (ob_get_level() > 0) {
                    ob_end_flush();
                }
            }
            $send = function (string $event, array $data) use ($testing) {
                echo 'event: '.$event."\n".'data: '.json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";
                if (! $testing) {
                    flush();
                }
            };

            try {
                $this->chat->run($turn, fn (string $event, array $data) => $send($event, $this->eventData($event, $data)));
            } catch (Throwable $e) {
                report($e);
                $send('error', ['error_code' => 'provider_error']);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function eventData(string $event, array $data): array
    {
        return match ($event) {
            'start' => [
                'conversation' => AiPayloads::conversation($data['conversation']->loadMissing(AiPayloads::RELATIONS)),
                'user_message' => AiPayloads::message($data['user_message']),
            ],
            'done' => [
                'conversation' => AiPayloads::conversation($data['conversation']->loadMissing(AiPayloads::RELATIONS)),
                'message' => AiPayloads::message($data['message']),
            ],
            default => $data,
        };
    }

    /**
     * The user's conversation, with the practice context a case / document
     * conversation needs; 404 when that case / document is out of reach.
     *
     * @return array{0: AiConversation, 1: ?PracticeContext}
     */
    private function find(Request $request, string $uuid): array
    {
        $user = $request->user();
        $conversation = AiConversation::query()
            ->with(AiPayloads::RELATIONS)
            ->where('user_id', $user->id)
            ->where('uuid', $uuid)
            ->firstOrFail();

        if (! ($conversation->kind ?? AiConversationKind::General)->confidential()) {
            return [$conversation, null];
        }

        $context = $this->practice->contextOrNull($user);
        $visible = AiConversation::query()->whereKey($conversation->id)->where(fn (Builder $q) => $this->visible($q, $context))->exists();
        if (! $visible || $context === null) {
            abort(404);
        }

        return [$conversation, $context];
    }

    /**
     * General conversations, plus case / document conversations of the
     * selected practice whose case / document the user can still open.
     */
    private function visible(Builder $query, ?PracticeContext $context): void
    {
        $query->where('kind', AiConversationKind::General->value);
        if ($context === null) {
            return;
        }
        $query->orWhere(fn (Builder $q) => $q
            ->where('kind', AiConversationKind::Case->value)
            ->where('organization_id', $context->organization->id)
            ->whereIn('case_id', $this->practice->cases($context)->select('cases.id')))
            ->orWhere(fn (Builder $q) => $q
                ->where('kind', AiConversationKind::Document->value)
                ->where('organization_id', $context->organization->id)
                ->whereIn('document_id', $this->documents->documents($context)->select('documents.id')));
    }

    /** @return array<string, array<int, mixed>> */
    private function turnRules(): array
    {
        return [
            'content' => ['nullable', 'required_without:action', 'string', 'max:'.(int) config('legalworkspace.ai.max_message_length', 8000), 'regex:/\S/u'],
            'action' => ['nullable', Rule::enum(AiAction::class)],
            'params' => ['nullable', 'array'],
            'params.act' => ['nullable', 'required_if:action,'.AiAction::ExplainLaw->value, 'string', 'max:120', 'regex:/\S/u'],
            'params.section' => ['nullable', 'required_if:action,'.AiAction::ExplainLaw->value, 'string', 'max:20', 'regex:/\S/u'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private function params(array $data, ?AiAction $action): array
    {
        if ($action !== AiAction::ExplainLaw) {
            return [];
        }

        return ['act' => trim((string) $data['params']['act']), 'section' => trim((string) $data['params']['section'])];
    }

    /**
     * @param  array<string, string>  $params
     * @param  string  $language  a prepared task's title is in the chat's language (in `auto`, the user's)
     */
    private function title(?string $content, ?AiAction $action, array $params, string $language): string
    {
        if ($content !== null && trim($content) !== '') {
            return AiChat::titleFrom($content);
        }

        return AiChat::titleFrom(__('ai.action_titles.'.$action?->value, $params, $language));
    }
}
