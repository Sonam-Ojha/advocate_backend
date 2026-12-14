<?php

namespace App\Http\Requests\Documents;

use App\Enums\DocumentAccessLevel;
use App\Enums\DocumentCategory;
use App\Rules\DocumentFile;
use App\Services\Documents\DocumentTags;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * POST /cases/{case}/documents/scan: page images (camera or files), each with
 * an optional crop (normalized 0..1) and clockwise rotation, combined into one
 * PDF (format=pdf) or kept as a single cropped image (format=image).
 */
class DocumentScanRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $max = (int) config('legalworkspace.documents.scan_max_pages', 30);

        return [
            'pages' => ['required', 'array', 'min:1', 'max:'.$max],
            'pages.*' => ['required', new DocumentFile(imagesOnly: true)],
            'crops' => ['nullable', 'array'],
            'crops.*' => ['nullable', 'array'],
            'crops.*.x' => ['required_with:crops.*', 'numeric', 'between:0,1'],
            'crops.*.y' => ['required_with:crops.*', 'numeric', 'between:0,1'],
            'crops.*.width' => ['required_with:crops.*', 'numeric', 'gt:0', 'max:1'],
            'crops.*.height' => ['required_with:crops.*', 'numeric', 'gt:0', 'max:1'],
            'rotations' => ['nullable', 'array'],
            'rotations.*' => ['nullable', 'integer', Rule::in([0, 90, 180, 270])],
            'format' => ['nullable', Rule::in(['pdf', 'image'])],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'category' => ['required', Rule::enum(DocumentCategory::class)],
            'folder' => ['nullable', 'uuid'],
            'access_level' => ['nullable', Rule::enum(DocumentAccessLevel::class)],
            'tags' => ['nullable', 'array', 'max:'.DocumentTags::MAX_PER_DOCUMENT],
            'tags.*' => ['string', 'max:'.DocumentTags::MAX_LENGTH],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($this->input('format') === 'image' && count((array) $this->file('pages', [])) > 1) {
                $v->errors()->add('format', __('documents.validation.image_single_page'));
            }
        });
    }
}
