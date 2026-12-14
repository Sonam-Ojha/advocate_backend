<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A document shared with one of its case's clients (revoked_at set when unshared). */
#[Fillable(['client_id', 'shared_by', 'shared_at', 'revoked_at', 'revoked_by'])]
#[Hidden(['id', 'document_id', 'client_id', 'shared_by', 'revoked_by'])]
class DocumentShare extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['shared_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
