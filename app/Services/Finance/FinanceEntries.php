<?php

namespace App\Services\Finance;

use App\Enums\FinanceAuditType;
use App\Enums\FinanceCategory;
use App\Enums\FinanceDirection;
use App\Models\FinanceCustomCategory;
use App\Models\FinanceEntry;
use App\Models\FinanceEntryFile;
use App\Services\Documents\DocumentFiles;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Expenses and "other income" of a practice (Phase 13). Client fee income is
 * not entered here: it is read from the client payments. An entry belongs to
 * the practice; it may name one of the practice's cases and clients. Deleting
 * keeps the row (soft delete) and writes the audit; bills and receipts live on
 * the private documents disk and are streamed through the API.
 */
class FinanceEntries
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly FinanceAuditLog $audit,
        private readonly DocumentFiles $files,
    ) {}

    /** @param  array<string, mixed>  $data  validated */
    public function create(PracticeContext $context, array $data): FinanceEntry
    {
        $entry = new FinanceEntry;
        $entry->forceFill([
            'organization_id' => $context->organization->id,
            'direction' => $data['direction'],
            'currency' => strtoupper((string) config('legalworkspace.finance.currency', 'INR')),
            'created_by' => $context->user->id,
        ]);
        $this->fill($context, $entry, $data);
        $entry->save();
        $this->audit->record($context->organization, $context->user, FinanceAuditType::EntryCreated, 'entry', $entry->uuid, [
            'direction' => $entry->direction->value, 'category' => $entry->category->value, 'amount_minor' => $entry->amount_minor,
        ]);

        return $entry;
    }

    /** @param  array<string, mixed>  $data  validated */
    public function update(PracticeContext $context, FinanceEntry $entry, array $data): FinanceEntry
    {
        $before = $entry->amount_minor;
        $this->fill($context, $entry, $data);
        $entry->forceFill(['updated_by' => $context->user->id])->save();
        $this->audit->record($context->organization, $context->user, FinanceAuditType::EntryUpdated, 'entry', $entry->uuid, [
            'amount_before_minor' => $before, 'amount_minor' => $entry->amount_minor, 'fields' => array_keys($data),
        ]);

        return $entry;
    }

    public function delete(PracticeContext $context, FinanceEntry $entry): void
    {
        $this->audit->record($context->organization, $context->user, FinanceAuditType::EntryDeleted, 'entry', $entry->uuid, [
            'direction' => $entry->direction->value, 'amount_minor' => $entry->amount_minor, 'entry_date' => $entry->entry_date->toDateString(),
        ]);
        $entry->delete();
    }

    public function addFile(PracticeContext $context, FinanceEntry $entry, UploadedFile $upload): FinanceEntryFile
    {
        $max = (int) config('legalworkspace.finance.entry_max_files', 5);
        if ($entry->files()->count() >= $max) {
            throw ValidationException::withMessages(['file' => __('finance.errors.too_many_files', ['count' => $max])]);
        }
        $disk = (string) config('legalworkspace.documents.disk', 'documents');
        $extension = mb_strtolower($upload->getClientOriginalExtension());
        // Generated path: never the uploaded file name.
        $path = 'finance/'.$context->organization->uuid.'/'.$entry->uuid.'/'.Str::uuid()->toString().'.'.$extension;
        $this->files->disk($disk)->putFileAs(dirname($path), $upload, basename($path));

        $file = new FinanceEntryFile;
        $file->forceFill([
            'entry_id' => $entry->id,
            'original_name' => mb_substr(trim((string) preg_replace('/[^\p{L}\p{N}\p{M} ._()-]+/u', '', $upload->getClientOriginalName())) ?: 'bill.'.$extension, 0, 200),
            'disk' => $disk,
            'path' => $path,
            'extension' => $extension,
            'mime_type' => (string) $upload->getMimeType(),
            'size_bytes' => (int) $upload->getSize(),
            'uploaded_by' => $context->user->id,
        ])->save();
        $this->audit->record($context->organization, $context->user, FinanceAuditType::FileAdded, 'entry', $entry->uuid, ['file' => $file->uuid]);

        return $file;
    }

    public function removeFile(PracticeContext $context, FinanceEntry $entry, string $fileUuid): void
    {
        $file = $entry->files()->where('uuid', $fileUuid)->firstOrFail();
        $this->files->disk($file->disk)->delete($file->path);
        $file->delete();
        $this->audit->record($context->organization, $context->user, FinanceAuditType::FileRemoved, 'entry', $entry->uuid, ['file' => $fileUuid]);
    }

    public function fileResponse(FinanceEntry $entry, string $fileUuid, bool $inline): StreamedResponse
    {
        $file = $entry->files()->where('uuid', $fileUuid)->firstOrFail();

        return $this->files->disk($file->disk)->response($file->path, $file->original_name, [
            'Content-Type' => $file->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Referrer-Policy' => 'no-referrer',
        ], $inline ? 'inline' : 'attachment');
    }

    /** @return Collection<int, FinanceCustomCategory> */
    public function categories(PracticeContext $context): Collection
    {
        return FinanceCustomCategory::query()->where('organization_id', $context->organization->id)->orderBy('name')->get();
    }

    public function addCategory(PracticeContext $context, FinanceDirection $direction, string $name): FinanceCustomCategory
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $key = mb_strtolower($name);
        $existing = FinanceCustomCategory::query()->where('organization_id', $context->organization->id)
            ->where('direction', $direction->value)->where('lookup_key', $key)->first();
        if ($existing !== null) {
            if (! $existing->is_active) {
                $existing->forceFill(['is_active' => true])->save();
            }

            return $existing;
        }
        $category = new FinanceCustomCategory;
        $category->forceFill([
            'organization_id' => $context->organization->id,
            'direction' => $direction,
            'name' => $name,
            'lookup_key' => $key,
            'created_by' => $context->user->id,
        ])->save();

        return $category;
    }

    /** A category in use is switched off (old entries keep it); an unused one is removed. */
    public function removeCategory(PracticeContext $context, string $uuid): void
    {
        $category = FinanceCustomCategory::query()->where('organization_id', $context->organization->id)->where('uuid', $uuid)->firstOrFail();
        if (FinanceEntry::withTrashed()->where('custom_category_id', $category->id)->exists()) {
            $category->forceFill(['is_active' => false])->save();
        } else {
            $category->delete();
        }
    }

    /** @param  array<string, mixed>  $data */
    private function fill(PracticeContext $context, FinanceEntry $entry, array $data): void
    {
        $direction = $entry->direction instanceof FinanceDirection ? $entry->direction : FinanceDirection::from((string) $entry->direction);

        if (array_key_exists('custom_category', $data) || array_key_exists('category', $data)) {
            $custom = null;
            if (! empty($data['custom_category'])) {
                $custom = FinanceCustomCategory::query()->where('organization_id', $context->organization->id)
                    ->where('uuid', $data['custom_category'])->where('direction', $direction->value)->first();
                if ($custom === null) {
                    throw ValidationException::withMessages(['custom_category' => __('finance.errors.category_unknown')]);
                }
            }
            $category = $custom !== null ? FinanceCategory::Custom : FinanceCategory::tryFrom((string) ($data['category'] ?? ''));
            if ($category === null || ($custom === null && $category->direction() !== $direction)) {
                throw ValidationException::withMessages(['category' => __('finance.errors.category_unknown')]);
            }
            $entry->forceFill(['category' => $category, 'custom_category_id' => $custom?->id]);
        }
        if (array_key_exists('case', $data)) {
            $entry->case_id = empty($data['case']) ? null : $this->practice->findCase($context, (string) $data['case'])->id;
        }
        if (array_key_exists('client', $data)) {
            $entry->client_id = empty($data['client']) ? null : $this->practice->findClient($context, (string) $data['client'])->id;
        }
        if (array_key_exists('amount_minor', $data)) {
            $entry->amount_minor = (int) $data['amount_minor'];
        }
        $entry->fill(array_intersect_key($data, array_flip(['entry_date', 'description', 'party', 'method', 'reference'])));
    }
}
