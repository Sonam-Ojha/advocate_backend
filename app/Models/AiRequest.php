<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One call to an AI provider (Phase 09): who, which provider and model,
 * tokens, latency, outcome and cost (an estimate from configured prices, or
 * zero for a local provider). Never holds the prompt or the answer.
 */
#[Fillable([
    'user_id', 'conversation_id', 'purpose', 'provider', 'model', 'attempt', 'status', 'error_code',
    'input_tokens', 'output_tokens', 'total_tokens', 'latency_ms', 'cost', 'cost_source', 'currency', 'created_at',
    'case_id', 'document_id',
])]
#[Hidden(['id', 'user_id', 'conversation_id', 'case_id', 'document_id'])]
class AiRequest extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    public const PURPOSE_CHAT = 'chat';

    public const PURPOSE_CONNECTION_TEST = 'connection_test';

    /** Phase 10: a turn of a case or document conversation, and document embeddings. */
    public const PURPOSE_CASE = 'case';

    public const PURPOSE_DOCUMENT = 'document';

    public const PURPOSE_EMBEDDING = 'embedding';

    /** Knowledge base: a Hindi question turned into English search terms by a local model (retrieval only). */
    public const PURPOSE_SEARCH_QUERY = 'search_query';

    /** Purposes that are a conversation turn (they count against the user's limits). */
    public const TURN_PURPOSES = [self::PURPOSE_CHAT, self::PURPOSE_CASE, self::PURPOSE_DOCUMENT];

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempt' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'total_tokens' => 'integer',
            'latency_ms' => 'integer',
            'cost' => 'decimal:6',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
