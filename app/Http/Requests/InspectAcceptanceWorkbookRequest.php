<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class InspectAcceptanceWorkbookRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'role' => ['required', 'in:aim,etl'],
            'worksheet_id' => ['required', 'string', 'max:80'],
            'header_row' => ['nullable', 'integer', 'min:1', 'max:'.config('acceptance.max_rows')],
        ];
    }
}
