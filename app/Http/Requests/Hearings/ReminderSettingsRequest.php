<?php

namespace App\Http\Requests\Hearings;

use Illuminate\Foundation\Http\FormRequest;

/** A practice's reminder timings: up to five distinct "days before" per audience (an empty list turns them off). */
class ReminderSettingsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $max = (int) config('legalworkspace.reminders.max_offsets', 5);
        $days = (int) config('legalworkspace.reminders.max_days_before', 30);

        return [
            'advocate_days' => ['present', 'array', "max:{$max}"],
            'advocate_days.*' => ['integer', 'distinct', "between:1,{$days}"],
            'client_days' => ['present', 'array', "max:{$max}"],
            'client_days.*' => ['integer', 'distinct', "between:1,{$days}"],
            'send_time' => ['required', 'date_format:H:i'],
            'client_reminders' => ['required', 'boolean'],
        ];
    }
}
