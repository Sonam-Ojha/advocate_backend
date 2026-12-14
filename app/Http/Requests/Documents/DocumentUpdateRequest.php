<?php

namespace App\Http\Requests\Documents;

use App\Enums\DocumentAccessLevel;
use App\Enums\DocumentCategory;
use App\Services\Documents\DocumentTags;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PATCH /documents/{document}: rename, describe, categorize, tag, move, change access. */
class DocumentUpdateRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'required', 'string', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'category' => ['sometimes', 'required', Rule::enum(DocumentCategory::class)],
            'folder' => ['sometimes', 'nullable', 'uuid'],
            'access_level' => ['sometimes', 'required', Rule::enum(DocumentAccessLevel::class)],
            'tags' => ['sometimes', 'array', 'max:'.DocumentTags::MAX_PER_DOCUMENT],
            'tags.*' => ['string', 'max:'.DocumentTags::MAX_LENGTH],
        ];
    }
}
