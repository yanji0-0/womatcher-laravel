<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class ExtractWorkOrdersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'file' => ['bail', 'required', 'file', 'extensions:pdf,xlsx', 'max:'.config('womatcher.max_upload_kilobytes')],
        ];
    }

    protected function failedValidation(Validator $validator): never
    {
        $hasUpload = array_key_exists('file', $this->allFiles());
        $file = $this->file('file');
        $maximumBytes = config('womatcher.max_upload_kilobytes') * 1024;

        if ($file !== null && $file->getSize() > $maximumBytes) {
            $maximumMegabytes = sprintf('%g', $maximumBytes / 1024 / 1024);

            throw new HttpResponseException(response()->json([
                'ok' => false,
                'error' => "The upload exceeds the {$maximumMegabytes} MB application limit.",
            ], 413));
        }

        throw new HttpResponseException(response()->json([
            'ok' => false,
            'error' => $hasUpload
                ? 'Only valid PDF or XLSX files are accepted.'
                : 'Upload one PDF or XLSX file to extract.',
        ], $hasUpload ? 422 : 400));
    }
}
