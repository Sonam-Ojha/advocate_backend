<?php

namespace App\Http\Requests\Practice;

use Illuminate\Foundation\Http\FormRequest;

/** A timeline event typed by the advocate (e.g. "Written statement filed"). */
class TimelineEventRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:3', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'occurred_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:1950-01-01', 'before_or_equal:2100-12-31'],
            'client_visible' => ['required', 'boolean'],
        ];
    }
}
