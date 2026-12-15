<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreAcceptanceWorkbookRequest extends FormRequest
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
            'file' => ['bail', 'required', 'file', 'extensions:xlsx', 'mimes:xlsx', 'max:'.config('acceptance.max_upload_kilobytes')],
            'slot' => ['required', 'in:aim,etl,combined'],
            'upload_mode' => ['required', 'in:separate,workbook'],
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

    public function messages(): array
    {
        return ['file.extensions' => 'Upload an XLSX workbook.', 'file.mimes' => 'The uploaded file is not a valid XLSX workbook.', 'file.max' => 'The workbook exceeds the 25 MB application limit.'];
    }
}
