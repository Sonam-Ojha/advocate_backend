<?php

namespace Tests\Support;

use App\Enums\DocumentAccessLevel;
use App\Enums\DocumentCategory;
use App\Enums\OcrStatus;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\LegalCase;
use App\Models\User;
use App\Services\Ai\Drivers\MockDriver;
use App\Services\Ai\Legal\LegalLibraryImporter;
use Illuminate\Support\Str;

/** Phase 10 test data: documents with extracted text, library imports, a recording mock AI. */
trait LegalAiTestHelpers
{
    protected function recordingAi(?string $answer = null): RecordingAiDriver
    {
        $this->useMockAi();
        $driver = new RecordingAiDriver;
        $driver->answer = $answer;
        $this->app->instance(MockDriver::class, $driver);

        return $driver;
    }

    protected function documentWithText(LegalCase $case, User $uploader, string $title, ?string $text, array $attributes = []): Document
    {
        $document = new Document;
        $document->forceFill([
            'organization_id' => $case->organization_id,
            'case_id' => $case->id,
            'title' => $title,
            'category' => DocumentCategory::Pleading,
            'access_level' => DocumentAccessLevel::CaseTeam,
            'uploaded_by' => $uploader->id,
            ...$attributes,
        ])->save();

        $version = new DocumentVersion;
        $version->forceFill([
            'document_id' => $document->id,
            'version_number' => 1,
            'disk' => 'documents',
            'path' => 'test/'.Str::uuid().'.txt',
            'original_name' => Str::slug($title).'.txt',
            'mime_type' => 'text/plain',
            'extension' => 'txt',
            'size_bytes' => strlen((string) $text),
            'checksum_sha256' => hash('sha256', (string) $text),
            'ocr_status' => $text !== null ? OcrStatus::Completed : OcrStatus::Pending,
            'ocr_text' => $text,
            'uploaded_by' => $uploader->id,
        ])->save();
        $document->forceFill(['current_version_id' => $version->id])->save();

        return $document->refresh();
    }

    /** @param  array<string, mixed>  $payload */
    protected function importLibrary(array $payload): void
    {
        app(LegalLibraryImporter::class)->import($payload);
    }

    /** @return array<string, mixed> */
    protected function bnsAct(): array
    {
        return [
            'kind' => 'act',
            'title' => 'Bharatiya Nyaya Sanhita, 2023',
            'short_name' => 'BNS',
            'aliases' => ['भारतीय न्याय संहिता'],
            'year' => 2023,
            'source_url' => 'https://www.indiacode.nic.in/handle/123456789/20062',
            'sections' => [
                ['number' => '103', 'heading' => 'Punishment for murder', 'text' => 'Whoever commits murder shall be punished with death or imprisonment for life, and shall also be liable to fine.'],
                ['number' => '318', 'heading' => 'Cheating', 'text' => 'Whoever, by deceiving any person, fraudulently or dishonestly induces the person so deceived to deliver any property commits cheating.'],
            ],
        ];
    }
}
