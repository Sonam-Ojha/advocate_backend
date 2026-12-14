<?php

namespace App\Services\Documents;

use App\Enums\DocumentActivityType;
use App\Enums\PlatformRole;
use App\Models\Document;
use App\Models\DocumentActivity;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Writes the document activity log: who did what, when, from which address.
 * Only structured data is stored (type + properties); the apps phrase each
 * entry in the reader's language. Previews are logged at most once per
 * person and document every few minutes, so opening a file is not noise.
 */
class DocumentActivityLogger
{
    /**
     * @param  array<string, mixed>  $properties
     */
    public function log(Document $document, DocumentActivityType $type, ?User $actor, array $properties = []): DocumentActivity
    {
        $request = app()->bound('request') ? request() : null;

        return $document->activities()->create([
            'case_id' => $document->case_id,
            'actor_id' => $actor?->id,
            'actor_role' => $actor === null ? null : ($actor->hasRole(PlatformRole::Client->value) ? 'client' : 'advocate'),
            'type' => $type,
            'properties' => $properties === [] ? null : $properties,
            'ip_address' => $request?->ip(),
            'occurred_at' => now(),
        ]);
    }

    /** Logs a preview unless the same person previewed this document recently. */
    public function viewed(Document $document, User $actor, string $versionUuid): void
    {
        $minutes = (int) config('legalworkspace.documents.view_log_minutes', 10);
        $key = "documents:viewed:{$document->id}:{$actor->id}";

        if (Cache::add($key, true, now()->addMinutes($minutes))) {
            $this->log($document, DocumentActivityType::Viewed, $actor, ['version' => $versionUuid]);
        }
    }
}
