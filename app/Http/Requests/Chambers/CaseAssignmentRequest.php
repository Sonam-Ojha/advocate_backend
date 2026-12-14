<?php

namespace App\Http\Requests\Chambers;

use Illuminate\Foundation\Http\FormRequest;

/** Responsible advocate and team of a case (member uuids). */
class CaseAssignmentRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'advocate_id' => ['required', 'uuid'],
            'team' => ['sometimes', 'array', 'max:'.(int) config('legalworkspace.chambers.max_team_size', 20)],
            'team.*' => ['uuid', 'distinct'],
        ];
    }
}
