<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ValidateAcceptanceMappingRequest extends FormRequest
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
            'upload_mode' => ['required', 'in:separate,workbook'],
            'aim' => ['required', 'array'], 'etl' => ['required', 'array'],
            'aim.workbook_id' => ['required', 'uuid'], 'etl.workbook_id' => ['required', 'uuid'],
            'aim.worksheet_id' => ['required', 'string'], 'etl.worksheet_id' => ['required', 'string'],
            'aim.header_row' => ['required', 'integer', 'min:1'], 'etl.header_row' => ['required', 'integer', 'min:1'],
            'aim.columns' => ['required', 'array'], 'etl.columns' => ['required', 'array'],
            'aim.columns.departure_date' => ['required', 'string'], 'aim.columns.aircraft' => ['required', 'string'], 'aim.columns.flight_number' => ['required', 'string'],
            'etl.columns.acceptance_date' => ['required', 'string'], 'etl.columns.aircraft' => ['required', 'string'], 'etl.columns.flight_number' => ['required', 'string'],
            'etl.columns.user_sign' => ['required', 'string'], 'etl.columns.flight_log_number' => ['required', 'string'],
            'acknowledgement' => ['nullable', 'array'],
            'acknowledgement.action' => ['nullable', 'string', 'max:80'],
            'acknowledgement.workspace_id' => ['nullable', 'string', 'max:200'],
            'acknowledgement.dataset_id' => ['nullable', 'string', 'max:200'],
            'acknowledgement.run_id' => ['nullable', 'uuid'],
            'acknowledgement.source_revision' => ['nullable', 'string', 'size:64'],
            'acknowledgement.review_state_revision' => ['nullable', 'string', 'size:64'],
            'acknowledgement.target_revision' => ['nullable', 'string', 'size:64'],
        ];
    }
}
