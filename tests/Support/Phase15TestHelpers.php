<?php

namespace Tests\Support;

use App\Enums\DocumentAccessLevel;
use App\Enums\DocumentCategory;
use App\Enums\NoteVisibility;
use App\Enums\OcrStatus;
use App\Models\CaseNote;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Hearing;
use App\Models\LegalCase;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phase 15 fixtures (preferences, onboarding, universal search, query counts). Use with
 * AuthTestHelpers and PracticeTestHelpers. Records are written directly (no files on disk):
 * these tests only read lists, they never download a file.
 */
trait Phase15TestHelpers
{
    /** A document on $case uploaded by $uploader, optionally shared with $shareWith. */
    protected function documentOn(LegalCase $case, User $uploader, array $attributes = [], ?Client $shareWith = null): Document
    {
        $document = new Document;
        $document->forceFill([
            'organization_id' => $case->organization_id,
            'case_id' => $case->id,
            'title' => 'Written statement',
            'category' => DocumentCategory::Pleading,
            'access_level' => DocumentAccessLevel::CaseTeam,
            'uploaded_by' => $uploader->id,
            ...$attributes,
        ])->save();

        $version = new DocumentVersion;
        $version->forceFill([
            'document_id' => $document->id,
            'version_number' => 1,
            'source' => 'upload',
            'disk' => 'documents',
            'path' => 'test/'.Str::uuid().'.pdf',
            'original_name' => 'file.pdf',
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size_bytes' => 100,
            'checksum_sha256' => str_repeat('a', 64),
            'ocr_status' => OcrStatus::NoText,
            'uploaded_by' => $uploader->id,
        ])->save();
        $document->forceFill(['current_version_id' => $version->id])->save();

        if ($shareWith !== null) {
            $document->shares()->create(['client_id' => $shareWith->id, 'shared_by' => $uploader->id, 'shared_at' => now()]);
        }

        return $document;
    }

    protected function noteOn(LegalCase $case, User $author, string $body, NoteVisibility $visibility = NoteVisibility::Private): CaseNote
    {
        $note = new CaseNote(['body' => $body, 'visibility' => $visibility]);
        $note->author_id = $author->id;
        $case->notes()->save($note);

        return $note;
    }

    protected function hearingOn(LegalCase $case, array $attributes = []): Hearing
    {
        return Hearing::factory()->create([
            'organization_id' => $case->organization_id,
            'case_id' => $case->id,
            ...$attributes,
        ]);
    }

    protected function taskFor(User $advocate, array $attributes = [], ?LegalCase $case = null): Task
    {
        $task = Task::factory()->make($attributes);
        $task->forceFill([
            'organization_id' => $case?->organization_id ?? $this->practiceOf($advocate)->id,
            'case_id' => $case?->id,
            'created_by' => $advocate->id,
            'assigned_to' => $advocate->id,
        ])->save();

        return $task;
    }

    /** Counts the SQL queries an API call runs. */
    protected function queriesFor(callable $call): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $call();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
