<?php

namespace App\Http\Requests\Tasks;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Create (POST) or edit (PATCH, partial) a task. `case_id` and
 * `assigned_to` are uuids; the controller checks they are in the
 * advocate's scope. due_time ("HH:MM", practice timezone) needs a due_date.
 */
class TaskRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (['title', 'description', 'due_date', 'due_time', 'case_id', 'assigned_to'] as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $value = trim($this->input($field));
                $merge[$field] = $value === '' && $field !== 'title' ? null : $value;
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
            'title' => [...$sometimes, 'required', 'string', 'min:3', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'priority' => [...$sometimes, 'required', Rule::enum(TaskPriority::class)],
            'status' => ['sometimes', 'required', Rule::enum(TaskStatus::class)],
            'due_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            'due_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'case_id' => ['sometimes', 'nullable', 'string', 'uuid'],
            'assigned_to' => ['sometimes', 'nullable', 'string', 'uuid'],
        ];
    }
}
