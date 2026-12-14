<?php

namespace App\Http\Controllers\Api\V1\Ai;

use App\Enums\AiConversationKind;
use App\Enums\AiProviderKey;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\LegalSource;
use App\Services\Ai\Legal\ProvisionGuard;

/**
 * Response shapes of the AI chat endpoints (Phase 09; Phase 10 adds kind,
 * context, actions, sources and checked citations).
 */
final class AiPayloads
{
    /** @return array<string, mixed> */
    public static function conversation(AiConversation $conversation): array
    {
        return [
            'uuid' => $conversation->uuid,
            'title' => $conversation->title,
            'language' => $conversation->language,
            'kind' => ($conversation->kind ?? AiConversationKind::General)->value,
            'context' => self::context($conversation),
            'message_count' => $conversation->message_count,
            'last_message_at' => $conversation->last_message_at?->toIso8601String(),
            'created_at' => $conversation->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function message(AiMessage $message): array
    {
        $provider = $message->provider !== null ? AiProviderKey::tryFrom($message->provider) : null;
        $citations = self::withLiveLibrary($message->citations ?? []);

        return [
            'uuid' => $message->uuid,
            'role' => $message->role,
            'content' => $message->content,
            'status' => $message->status,
            'error_code' => $message->error_code,
            'provider' => $message->provider,
            // An answer the server wrote from the library (ProvisionGuard) names the library, not a provider.
            'provider_label' => $message->provider === ProvisionGuard::PROVIDER ? __('ai.library_answer.provider_label') : $provider?->label(),
            'model' => $message->model,
            'used_fallback' => $message->used_fallback,
            'input_tokens' => $message->input_tokens,
            'output_tokens' => $message->output_tokens,
            'action' => $message->action,
            'params' => $message->params,
            'sources' => $message->sources ?? [],
            'citations' => $citations,
            'verification' => [
                'verified' => count(array_filter($citations, fn ($c) => ($c['status'] ?? null) === 'verified')),
                'not_verified' => count(array_filter($citations, fn ($c) => ($c['status'] ?? null) !== 'verified')),
            ],
            'partial' => (bool) $message->partial,
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }

    /**
     * A citation verified against a library entry that a Super Admin has since deleted is no
     * longer verified: it is shown as not verified, without the (dead) link.
     *
     * @param  list<array<string, mixed>>  $citations
     * @return list<array<string, mixed>>
     */
    private static function withLiveLibrary(array $citations): array
    {
        $uuids = [];
        foreach ($citations as $citation) {
            if (($citation['status'] ?? null) === 'verified' && ($citation['source']['type'] ?? null) === 'library') {
                $uuids[] = (string) ($citation['source']['uuid'] ?? '');
            }
            if (isset($citation['law']['uuid'])) {
                $uuids[] = (string) $citation['law']['uuid'];
            }
        }
        if ($uuids === []) {
            return $citations;
        }
        // Phase 16: an entry that was archived (or never published) no longer backs a stored answer.
        $live = LegalSource::query()->published()->whereIn('uuid', array_unique($uuids))->pluck('uuid')->all();

        return array_map(function (array $citation) use ($live): array {
            if (($citation['status'] ?? null) === 'verified' && ($citation['source']['type'] ?? null) === 'library'
                && ! in_array($citation['source']['uuid'] ?? null, $live, true)) {
                $citation['status'] = 'not_verified';
                $citation['source'] = null;
            }
            if (isset($citation['law']['uuid']) && ! in_array($citation['law']['uuid'], $live, true)) {
                unset($citation['law']);
            }

            return $citation;
        }, $citations);
    }

    /** @return array{case: array<string, mixed>|null, document: array<string, mixed>|null} */
    private static function context(AiConversation $conversation): array
    {
        $case = $conversation->case_id !== null ? $conversation->legalCase : null;
        $document = $conversation->document_id !== null ? $conversation->document : null;

        return [
            'case' => $case !== null ? ['uuid' => $case->uuid, 'title' => $case->title, 'case_number' => $case->case_number] : null,
            'document' => $document !== null ? [
                'uuid' => $document->uuid,
                'title' => $document->title,
                'case_uuid' => $case?->uuid,
            ] : null,
        ];
    }

    /** Relations the payload reads (eager load for lists). */
    public const RELATIONS = ['legalCase:id,uuid,title,case_number', 'document:id,uuid,title,case_id'];
}
