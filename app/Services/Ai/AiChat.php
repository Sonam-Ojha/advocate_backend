<?php

namespace App\Services\Ai;

use App\Enums\AiAction;
use App\Enums\AiConversationKind;
use App\Enums\AiProviderKey;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiRequest;
use App\Models\User;
use App\Services\Ai\Legal\CitationVerifier;
use App\Services\Ai\Legal\LegalLibrary;
use App\Services\Ai\Legal\ProvisionGuard;
use App\Services\Ai\Legal\ReferenceGuard;
use App\Services\Ai\Legal\ReferenceStream;
use App\Services\Features\FeatureGate;
use App\Services\Practice\PracticeContext;
use App\Support\Api\ApiAbort;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs one assistant turn (Phase 09 chat, Phase 10 case / document / law
 * tasks): checks the feature, limits and external-provider consent, builds the
 * grounding, stores the user's message, calls the providers in order (default,
 * then fallbacks; streamed when asked), checks the answer's citations and
 * stores it with its sources. Every provider call is recorded in ai_requests
 * (tokens, latency, cost, case / document) without the text. Case and
 * document conversations use local providers only (owner decision).
 */
class AiChat
{
    public function __construct(
        private readonly AiProviders $providers,
        private readonly AiUsage $usage,
        private readonly AiGroundingBuilder $grounding,
        private readonly CitationVerifier $verifier,
        private readonly AiEmbeddings $embeddings,
        private readonly LegalLibrary $library,
        private readonly ReferenceGuard $references,
    ) {}

    /** The `ai_assistant` feature for this person (FeatureGate; without a user: the global switch). */
    public function enabled(?User $user = null): bool
    {
        return app(FeatureGate::class)->enabled('ai_assistant', $user);
    }

    /**
     * What the chat screen needs to know before sending.
     *
     * @return array<string, mixed>
     */
    public function status(User $user): array
    {
        $enabled = $this->enabled($user);
        $chain = $enabled ? $this->providers->chain() : [];
        $settings = $this->usage->userSettings($user);
        $consented = $settings->external_consent_at !== null;
        $external = array_values(array_filter($chain, fn (AiProviderSettings $s) => $s->isExternal()));
        $local = array_values(array_filter($chain, fn (AiProviderSettings $s) => ! $s->isExternal()));

        $reason = match (true) {
            ! $enabled => 'disabled',
            $chain === [] => 'not_configured',
            $local === [] && ! $consented => 'consent_required',
            default => null,
        };

        return [
            'available' => $reason === null,
            'reason' => $reason,
            'uses_external_provider' => $external !== [],
            'external_consent_at' => $settings->external_consent_at?->toIso8601String(),
            'providers' => array_map(fn (AiProviderSettings $s) => [
                'provider' => $s->key->value,
                'label' => $s->key->label(),
                'external' => $s->isExternal(),
            ], $chain),
            'languages' => AiPrompts::LANGUAGES,
            'max_message_length' => (int) config('legalworkspace.ai.max_message_length', 8000),
            'case_data_shared' => false,
            'local_available' => $local !== [],
            'case_ai_available' => $enabled && $local !== [],
            'document_search' => ! $enabled || $local === [] ? 'unavailable' : ($this->embeddings->available() ? 'semantic' : 'keyword'),
            'library' => $this->library->counts(),
            'actions' => [
                AiConversationKind::General->value => array_map(fn (AiAction $a) => $a->value, AiConversationKind::General->actions()),
                AiConversationKind::Case->value => array_map(fn (AiAction $a) => $a->value, AiConversationKind::Case->actions()),
                AiConversationKind::Document->value => array_map(fn (AiAction $a) => $a->value, AiConversationKind::Document->actions()),
            ],
            'streaming' => true,
            'usage' => $this->usage->summary($user),
        ];
    }

    /** Records the user's acknowledgement that messages may go to an external provider. */
    public function consent(User $user): void
    {
        $settings = $this->usage->userSettings($user);
        $settings->external_consent_at = now();
        $settings->save();
    }

    public function withdrawConsent(User $user): void
    {
        $settings = $this->usage->userSettings($user);
        if ($settings->exists) {
            $settings->external_consent_at = null;
            $settings->save();
        }
    }

    /**
     * Runs a whole turn without streaming.
     *
     * @param  array<string, string>  $params
     * @return array{user: AiMessage, assistant: AiMessage}
     */
    public function send(User $user, AiConversation $conversation, ?string $content, ?AiAction $action = null, array $params = [], ?PracticeContext $context = null): array
    {
        return $this->run($this->prepare($user, $conversation, $content, $action, $params, $context));
    }

    /**
     * Checks everything (feature, providers, local-only rule for case and
     * document data, consent, limits, grounding) and stores the user's message.
     * Anything refused stops here with a normal error response.
     *
     * @param  array<string, string>  $params
     */
    public function prepare(User $user, AiConversation $conversation, ?string $content, ?AiAction $action = null, array $params = [], ?PracticeContext $context = null): AiTurn
    {
        if (! $this->enabled($user)) {
            ApiAbort::with(__('ai.disabled'), 'ai_disabled', 403);
        }

        $kind = $conversation->kind ?? AiConversationKind::General;
        if ($action !== null && $action->kind() !== $kind) {
            ApiAbort::with(__('ai.action_invalid'), 'ai_action_invalid', 422);
        }

        $chain = $this->providers->chain();
        if ($kind->confidential()) {
            // Owner decision (Phase 10): case and document data stay on local providers.
            $chain = array_values(array_filter($chain, fn (AiProviderSettings $s) => ! $s->isExternal()));
            if ($chain === []) {
                ApiAbort::with(__('ai.local_unavailable'), 'ai_local_unavailable', 503);
            }
        } elseif ($chain === []) {
            ApiAbort::with(__('ai.unavailable'), 'ai_unavailable', 503);
        }
        $primary = $chain[0]->key;
        if (! $kind->confidential() && $this->usage->userSettings($user)->external_consent_at === null) {
            $chain = array_values(array_filter($chain, fn (AiProviderSettings $s) => ! $s->isExternal()));
            if ($chain === []) {
                ApiAbort::with(__('ai.consent_required'), 'ai_consent_required', 403);
            }
        }
        // Phase 16: the request limits are checked and a slot is held in one locked step (released when run() ends).
        $reservation = $this->usage->reserve($user);
        try {
            return $this->accept($user, $conversation, $content, $action, $params, $context, $chain, $primary, $kind, $reservation->id);
        } catch (Throwable $e) {
            $this->usage->release($reservation->id);
            throw $e;
        }
    }

    /**
     * @param  array<string, string>  $params
     * @param  list<AiProviderSettings>  $chain
     */
    private function accept(User $user, AiConversation $conversation, ?string $content, ?AiAction $action, array $params, ?PracticeContext $context, array $chain, AiProviderKey $primary, AiConversationKind $kind, int $reservation): AiTurn
    {
        $content = $content !== null && trim($content) !== '' ? trim($content) : null;
        $question = $action !== null ? AiPrompts::action($action, $params, $content) : (string) $content;
        $language = $this->turnLanguage($user, $conversation, $content);
        $grounding = $this->grounding->build($conversation, $context, $question, $action, $params, $content, $language);

        $userMessage = DB::transaction(function () use ($conversation, $content, $action, $params) {
            $message = $conversation->messages()->create([
                'role' => 'user',
                'content' => $content,
                'status' => 'completed',
                'action' => $action?->value,
                'params' => $params !== [] ? $params : null,
            ]);
            $conversation->message_count++;
            $conversation->last_message_at = now();
            $conversation->save();

            return $message;
        });

        $history = $this->history($conversation);
        $last = array_key_last($history);
        if ($last !== null && $history[$last]['role'] === 'user') {
            $history[$last]['content'] = AiPrompts::withContext($history[$last]['content'], $grounding->context, $language);
        }

        return new AiTurn(
            user: $user,
            conversation: $conversation,
            chain: $chain,
            primary: $primary,
            request: new AiChatRequest(
                system: AiPrompts::system($language, $kind),
                messages: $history,
                maxOutputTokens: $this->providers->maxOutputTokens(),
            ),
            grounding: $grounding,
            userMessage: $userMessage,
            action: $action,
            reservation: $reservation,
        );
    }

    /**
     * Calls the providers in order and stores the answer (with its sources and
     * checked citations) or the failure. With `$emit`, the answer is streamed:
     * events start, sources, delta… and done. A provider that fails before
     * sending text falls back to the next one; after text was sent the turn
     * fails (the partial text is not kept).
     *
     * @param  (callable(string, array<string, mixed>): void)|null  $emit
     * @return array{user: AiMessage, assistant: AiMessage}
     */
    public function run(AiTurn $turn, ?callable $emit = null): array
    {
        try {
            return $this->runTurn($turn, $emit);
        } finally {
            $this->usage->release($turn->reservation);
        }
    }

    /**
     * @param  (callable(string, array<string, mixed>): void)|null  $emit
     * @return array{user: AiMessage, assistant: AiMessage}
     */
    private function runTurn(AiTurn $turn, ?callable $emit): array
    {
        $conversation = $turn->conversation;
        if ($emit !== null) {
            $emit('start', ['conversation' => $conversation, 'user_message' => $turn->userMessage]);
            $emit('sources', ['sources' => $turn->grounding->sources]);
        }
        if ($turn->grounding->direct !== null) {
            return $this->answerFromLibrary($turn, $emit);
        }

        // What a reference in the answer may rest on: the material given, the question and the earlier turns.
        $known = implode("\n", array_map(fn (array $message) => (string) $message['content'], $turn->request->messages));
        $guard = ReferenceGuard::mode() !== 'off' ? $this->references->index($known) : null;

        $result = null;
        $used = null;
        $record = null;
        $error = null;
        foreach ($turn->chain as $index => $settings) {
            $started = hrtime(true);
            $sent = false;
            // A streamed answer is passed on sentence by sentence, so a reference from memory is never shown.
            $stream = $emit !== null && $guard !== null
                ? new ReferenceStream(
                    fn (string $sentence) => $this->references->allows($sentence, $this->references->index($known, $this->verifier->verify($sentence, $turn->grounding->documents)['citations'])),
                    fn (string $text) => $emit('delta', ['text' => $text]),
                )
                : null;
            $pass = function (string $text) use ($emit, $stream, &$sent) {
                $sent = $sent || $text !== '';
                if ($stream !== null) {
                    $stream->write($text);
                } elseif ($emit !== null && $text !== '') {
                    $emit('delta', ['text' => $text]);
                }
            };
            try {
                $driver = $this->providers->driver($settings->key);
                if ($emit !== null && $driver instanceof AiStreamingDriver) {
                    $result = $driver->stream($turn->request, $settings, $pass);
                } else {
                    $result = $driver->chat($turn->request, $settings);
                    $pass($result->text);
                }
                $stream?->end();
                $used = $settings;
                $record = $this->record($turn->user, $conversation, $settings, $index + 1, $started, $result);
                break;
            } catch (AiProviderException $e) {
                $result = null;
                $error = $e;
                $this->record($turn->user, $conversation, $settings, $index + 1, $started, null, $e);
                if ($sent || ! $e->allowsFallback()) {
                    break;
                }
            }
        }

        // The model cites library texts by their label; the exact title and citation are written here.
        $text = $result !== null ? $turn->grounding->expandLabels($result->text) : null;
        $checked = $text !== null
            ? $this->verifier->verify($text, $turn->grounding->documents)
            : ['citations' => [], 'verification' => ['verified' => 0, 'not_verified' => 0]];
        if ($text !== null && $guard !== null) {
            $guarded = $this->references->filter($text, $known, $checked['citations'], AiPrompts::resolve($this->turnLanguage($turn->user, $conversation, $turn->userMessage->content), $turn->userMessage->content));
            if ($guarded['removed'] > 0) {
                $text = $guarded['text'];
                $checked = $this->verifier->verify($text, $turn->grounding->documents);
            }
        }

        $assistant = DB::transaction(function () use ($turn, $conversation, $result, $text, $used, $record, $error, $checked) {
            $message = $conversation->messages()->create($result !== null && $used !== null ? [
                'role' => 'assistant',
                'content' => $text,
                'status' => 'completed',
                'provider' => $used->key->value,
                'model' => $result->model,
                'used_fallback' => $used->key !== $turn->primary,
                'input_tokens' => $result->inputTokens,
                'output_tokens' => $result->outputTokens,
                'ai_request_id' => $record?->id,
                'action' => $turn->action?->value,
                'sources' => $turn->grounding->sources,
                'citations' => $checked['citations'],
                'partial' => $turn->grounding->partial,
            ] : [
                'role' => 'assistant',
                'content' => null,
                'status' => 'failed',
                'error_code' => $error?->errorCode ?? AiProviderException::PROVIDER_ERROR,
                'action' => $turn->action?->value,
            ]);
            $conversation->message_count++;
            $conversation->last_message_at = now();
            $conversation->save();

            return $message;
        });

        if ($emit !== null) {
            $emit('done', ['conversation' => $conversation, 'message' => $assistant]);
        }

        return ['user' => $turn->userMessage, 'assistant' => $assistant];
    }

    /**
     * A provision the library holds no text of (ProvisionGuard): the server
     * answers itself — no provider is called, nothing is counted against the
     * limits, and no model can make the wording up.
     *
     * @param  (callable(string, array<string, mixed>): void)|null  $emit
     * @return array{user: AiMessage, assistant: AiMessage}
     */
    private function answerFromLibrary(AiTurn $turn, ?callable $emit): array
    {
        $conversation = $turn->conversation;
        $text = (string) $turn->grounding->direct;
        if ($emit !== null) {
            $emit('delta', ['text' => $text]);
        }
        $checked = $this->verifier->verify($text, $turn->grounding->documents);

        $assistant = DB::transaction(function () use ($turn, $conversation, $text, $checked) {
            $message = $conversation->messages()->create([
                'role' => 'assistant',
                'content' => $text,
                'status' => 'completed',
                'provider' => ProvisionGuard::PROVIDER,
                'used_fallback' => false,
                'action' => $turn->action?->value,
                'sources' => [],
                'citations' => $checked['citations'],
                'partial' => false,
            ]);
            $conversation->message_count++;
            $conversation->last_message_at = now();
            $conversation->save();

            return $message;
        });

        if ($emit !== null) {
            $emit('done', ['conversation' => $conversation, 'message' => $assistant]);
        }

        return ['user' => $turn->userMessage, 'assistant' => $assistant];
    }

    /**
     * Recent completed turns, oldest first, starting with the user and with
     * no two turns of the same role in a row (merged). A prepared task without
     * text is replayed as its instruction.
     *
     * @return array<int, array{role: string, content: string}>
     */
    private function history(AiConversation $conversation): array
    {
        $limit = max(2, (int) config('legalworkspace.ai.history_messages', 20));
        $rows = $conversation->messages()
            ->where('status', 'completed')
            ->where(fn ($q) => $q->whereNotNull('content')->orWhereNotNull('action'))
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['role', 'content', 'action', 'params'])
            ->reverse()
            ->values();

        $turns = [];
        foreach ($rows as $row) {
            if ($turns === [] && $row->role !== 'user') {
                continue;
            }
            $content = (string) $row->content;
            $action = $row->role === 'user' && $row->action !== null ? AiAction::tryFrom($row->action) : null;
            if ($action !== null) {
                $content = AiPrompts::action($action, (array) ($row->params ?? []), $row->content);
            }
            if ($content === '') {
                continue;
            }
            $last = array_key_last($turns);
            if ($last !== null && $turns[$last]['role'] === $row->role) {
                $turns[$last]['content'] .= "\n\n".$content;

                continue;
            }
            $turns[] = ['role' => $row->role, 'content' => $content];
        }

        return $turns;
    }

    private function record(
        User $user,
        AiConversation $conversation,
        AiProviderSettings $settings,
        int $attempt,
        int $started,
        ?AiChatResult $result,
        ?AiProviderException $error = null,
    ): AiRequest {
        $input = $result?->inputTokens ?? 0;
        $output = $result?->outputTokens ?? 0;
        $cost = $result !== null ? AiCost::for($settings, $input, $output) : ['cost' => null, 'cost_source' => null, 'currency' => null];

        return AiRequest::query()->create([
            'user_id' => $user->id,
            'conversation_id' => $conversation->id,
            'case_id' => $conversation->case_id,
            'document_id' => $conversation->document_id,
            'purpose' => match ($conversation->kind) {
                AiConversationKind::Case => AiRequest::PURPOSE_CASE,
                AiConversationKind::Document => AiRequest::PURPOSE_DOCUMENT,
                default => AiRequest::PURPOSE_CHAT,
            },
            'provider' => $settings->key->value,
            'model' => $result?->model ?? $settings->model,
            'attempt' => $attempt,
            'status' => $result !== null ? 'succeeded' : ($error?->errorCode === AiProviderException::REFUSED ? 'refused' : 'failed'),
            'error_code' => $error?->errorCode,
            'input_tokens' => $input,
            'output_tokens' => $output,
            'total_tokens' => $input + $output,
            'latency_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
            ...$cost,
            'created_at' => now(),
        ]);
    }

    /** The answer language of a turn: the chat's, or in `auto` the question's (the user's for a prepared task). */
    private function turnLanguage(User $user, AiConversation $conversation, ?string $typed): string
    {
        return AiPrompts::forTurn($conversation->language, $typed, $user->preferred_locale ?: app()->getLocale());
    }

    public static function titleFrom(string $content): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $content));

        return Str::limit($title, 80, '…') ?: 'Conversation';
    }
}
