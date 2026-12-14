<?php

namespace App\Http\Requests\Documents;

use App\Enums\DocumentAccessLevel;
use App\Enums\DocumentCategory;
use App\Rules\DocumentFile;
use App\Services\Documents\DocumentTags;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /cases/{case}/documents: one or more files, one document each. */
class DocumentUploadRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $max = (int) config('legalworkspace.documents.max_files_per_upload', 10);

        return [
            'files' => ['required', 'array', 'min:1', 'max:'.$max],
            'files.*' => ['required', new DocumentFile],
            // A title is only used when one file is uploaded; otherwise each file's name becomes its title.
            'title' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'category' => ['required', Rule::enum(DocumentCategory::class)],
            'folder' => ['nullable', 'uuid'],
            'access_level' => ['nullable', Rule::enum(DocumentAccessLevel::class)],
            'tags' => ['nullable', 'array', 'max:'.DocumentTags::MAX_PER_DOCUMENT],
            'tags.*' => ['string', 'max:'.DocumentTags::MAX_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['files.*' => __('documents.attributes.file')];
    }
}
