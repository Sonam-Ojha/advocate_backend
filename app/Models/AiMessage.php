<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message of an AI conversation (Phase 09): the user's question or the
 * assistant's answer (or a failed answer with an error code).
 */
#[Fillable([
    'conversation_id', 'role', 'content', 'status', 'error_code', 'provider', 'model', 'used_fallback',
    'input_tokens', 'output_tokens', 'ai_request_id', 'action', 'params', 'sources', 'citations', 'partial',
])]
#[Hidden(['id', 'conversation_id', 'ai_request_id'])]
class AiMessage extends Model
{
    use HasUuids;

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
            'used_fallback' => 'boolean',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'params' => 'array',
            'sources' => 'array',
            'citations' => 'array',
            'partial' => 'boolean',
        ];
    }

    /** @return BelongsTo<AiConversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'conversation_id');
    }
}
