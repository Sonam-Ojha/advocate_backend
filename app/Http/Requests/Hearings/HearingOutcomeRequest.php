<?php

namespace App\Http\Requests\Hearings;

use App\Enums\HearingStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Record what happened at a scheduled hearing: held, adjourned or
 * cancelled. `next_hearing` (date required, time / purpose / courtroom
 * optional) schedules the following hearing, linked to this one; the
 * controller checks that it comes after this hearing.
 */
class HearingOutcomeRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (['outcome', 'adjournment_reason'] as $field) {
            if (is_string($this->input($field))) {
                $value = trim($this->input($field));
                $merge[$field] = $value === '' ? null : $value;
            }
        }
        $next = $this->input('next_hearing');
        if (is_array($next)) {
            foreach (['hearing_time', 'purpose', 'courtroom'] as $field) {
                if (isset($next[$field]) && is_string($next[$field])) {
                    $next[$field] = trim($next[$field]) === '' ? null : trim($next[$field]);
                }
            }
            $merge['next_hearing'] = ($next['hearing_date'] ?? '') === '' ? null : $next;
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
        return [
            'status' => ['required', Rule::in(array_map(fn (HearingStatus $s) => $s->value, HearingStatus::outcomes()))],
            'outcome' => ['nullable', 'string', 'max:5000'],
            'adjournment_reason' => ['nullable', 'string', 'max:300'],
            'next_hearing' => ['nullable', 'array', 'prohibited_if:status,cancelled'],
            'next_hearing.hearing_date' => ['required_with:next_hearing', 'date_format:Y-m-d', 'before_or_equal:2100-12-31'],
            'next_hearing.hearing_time' => ['nullable', 'date_format:H:i'],
            'next_hearing.purpose' => ['nullable', 'string', 'max:200'],
            'next_hearing.courtroom' => ['nullable', 'string', 'max:100'],
        ];
    }
}
