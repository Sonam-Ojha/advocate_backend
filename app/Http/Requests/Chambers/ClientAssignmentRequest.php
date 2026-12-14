<?php

namespace App\Http\Requests\Chambers;

use Illuminate\Foundation\Http\FormRequest;

/** Responsible advocate of a client (member uuid). */
class ClientAssignmentRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'advocate_id' => ['required', 'uuid'],
        ];
    }
}
