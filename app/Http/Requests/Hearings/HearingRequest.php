<?php

namespace App\Http\Requests\Hearings;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Schedule (POST) or edit (PATCH, partial) a hearing. hearing_time is
 * "HH:MM" local time in the practice timezone. `outcome` and
 * `adjournment_reason` correct an outcome already recorded (PATCH only).
 */
class HearingRequest extends FormRequest
{
    private const TEXT = ['court_name', 'courtroom', 'judge_name', 'purpose', 'notes', 'outcome', 'adjournment_reason'];

    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach ([...self::TEXT, 'hearing_time'] as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $value = trim($this->input($field));
                $merge[$field] = $value === '' ? null : $value;
            }
        }
        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $sometimes = $this->isMethod('post') ? [] : ['sometimes'];

        return [
            'hearing_date' => [...$sometimes, 'required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            'hearing_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'court_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'courtroom' => ['sometimes', 'nullable', 'string', 'max:100'],
            'judge_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'purpose' => ['sometimes', 'nullable', 'string', 'max:200'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'outcome' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'adjournment_reason' => ['sometimes', 'nullable', 'string', 'max:300'],
            // Phase 08: the member attending (user uuid of an active member); others than yourself need work.assign.
            'assigned_to' => ['sometimes', 'nullable', 'uuid'],
        ];
    }
}
