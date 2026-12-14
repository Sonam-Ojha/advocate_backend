<?php

namespace App\Http\Requests\Practice;

use App\Enums\NoteVisibility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CaseNoteRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $sometimes = $this->isMethod('post') ? [] : ['sometimes'];

        return [
            'body' => [...$sometimes, 'required', 'string', 'max:5000'],
            'visibility' => [...$sometimes, 'required', Rule::enum(NoteVisibility::class)],
        ];
    }
}
