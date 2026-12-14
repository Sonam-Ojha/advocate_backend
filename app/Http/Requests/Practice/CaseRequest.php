<?php

namespace App\Http\Requests\Practice;

use App\Enums\CaseCategory;
use App\Enums\CasePriority;
use App\Enums\CaseStatus;
use App\Enums\ClientSide;
use App\Models\LegalCase;
use App\Services\Practice\PracticeAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Create (POST) or update (PATCH, partial) a case.
 *
 * `client_ids` are client uuids; the controller checks they belong to the
 * advocate's practice scope. `acts` replaces the case's Acts and sections.
 * CNR (eCourts Case Number Record) is 16 characters: 4 letters + 12 digits,
 * unique within the practice.
 */
class CaseRequest extends FormRequest
{
    private function creating(): bool
    {
        return $this->isMethod('post');
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        if ($this->has('cnr_number') && is_string($this->input('cnr_number'))) {
            $cnr = strtoupper((string) preg_replace('/[\s\-\/]/', '', $this->input('cnr_number')));
            $merge['cnr_number'] = $cnr === '' ? null : $cnr;
        }
        foreach ([
            'title', 'case_number', 'case_type', 'court_name', 'court_location', 'judge_name',
            'petitioner', 'respondent', 'opposing_advocate', 'description',
        ] as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $value = trim($this->input($field));
                $merge[$field] = $value === '' && $field !== 'title' ? null : $value;
            }
        }
        foreach (['filing_year', 'filed_on', 'next_hearing_date', 'client_side'] as $field) {
            if ($this->input($field) === '') {
                $merge[$field] = null;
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
        $sometimes = $this->creating() ? [] : ['sometimes'];
        $organizationId = app(PracticeAccess::class)->context($this->user())->organization->id;
        $routeCase = $this->route('case');
        $ignoreCaseId = is_string($routeCase)
            ? LegalCase::query()->where('organization_id', $organizationId)->where('uuid', $routeCase)->value('id')
            : null;

        return [
            'title' => [...$sometimes, 'required', 'string', 'min:3', 'max:200'],
            'case_number' => [...$sometimes, 'nullable', 'string', 'max:100'],
            'cnr_number' => [
                ...$sometimes, 'nullable', 'string', 'regex:/^[A-Z]{4}\d{12}$/',
                Rule::unique('cases', 'cnr_number')
                    ->where(fn ($q) => $q->where('organization_id', $organizationId))
                    ->ignore($ignoreCaseId),
            ],
            'filing_year' => [...$sometimes, 'nullable', 'integer', 'between:1900,'.(now()->year + 1)],
            'category' => [...$sometimes, 'required', Rule::enum(CaseCategory::class)],
            'case_type' => [...$sometimes, 'nullable', 'string', 'max:100'],
            'court_name' => [...$sometimes, 'nullable', 'string', 'max:200'],
            'court_location' => [...$sometimes, 'nullable', 'string', 'max:150'],
            'judge_name' => [...$sometimes, 'nullable', 'string', 'max:150'],
            'petitioner' => [...$sometimes, 'nullable', 'string', 'max:500'],
            'respondent' => [...$sometimes, 'nullable', 'string', 'max:500'],
            'opposing_advocate' => [...$sometimes, 'nullable', 'string', 'max:200'],
            'client_side' => [...$sometimes, 'nullable', Rule::enum(ClientSide::class)],
            'status' => [...$sometimes, 'required', Rule::enum(CaseStatus::class)],
            'priority' => [...$sometimes, 'required', Rule::enum(CasePriority::class)],
            'filed_on' => [...$sometimes, 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'next_hearing_date' => [...$sometimes, 'nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            'description' => [...$sometimes, 'nullable', 'string', 'max:10000'],
            'client_ids' => [...$sometimes, 'required', 'array', 'min:1', 'max:20'],
            'client_ids.*' => ['required', 'string', 'uuid', 'distinct'],
            'acts' => [...$sometimes, 'nullable', 'array', 'max:30'],
            'acts.*.act' => ['required', 'string', 'max:200'],
            'acts.*.sections' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'cnr_number.regex' => __('practice.validation.cnr_format'),
            'cnr_number.unique' => __('practice.validation.cnr_unique'),
            'client_ids.required' => __('practice.validation.client_required'),
            'client_ids.min' => __('practice.validation.client_required'),
        ];
    }
}
