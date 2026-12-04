<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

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
            'file' => [
                'bail',
                'required',
                'file',
                'extensions:pdf,xlsx',
                'mimes:pdf,xlsx',
                'max:'.config('womatcher.max_upload_kilobytes'),
            ],
        ];
    }

    protected function failedValidation(Validator $validator): never
    {
        $failedRules = array_map(
            strtolower(...),
            array_keys($validator->failed()['file'] ?? []),
        );
        $file = $this->file('file');

        if ($file instanceof UploadedFile && $file->getError() !== UPLOAD_ERR_OK) {
            $uploadFailure = match ($file->getError()) {
                UPLOAD_ERR_INI_SIZE => [
                    'status' => 413,
                    'error' => 'The upload exceeds the PHP upload_max_filesize limit.',
                    'name' => 'UPLOAD_ERR_INI_SIZE',
                ],
                UPLOAD_ERR_FORM_SIZE => [
                    'status' => 413,
                    'error' => 'The upload exceeds the form upload limit.',
                    'name' => 'UPLOAD_ERR_FORM_SIZE',
                ],
                UPLOAD_ERR_PARTIAL => [
                    'status' => 400,
                    'error' => 'The upload was interrupted before it completed. Please retry the upload.',
                    'name' => 'UPLOAD_ERR_PARTIAL',
                ],
                UPLOAD_ERR_NO_TMP_DIR => [
                    'status' => 500,
                    'error' => 'The server could not create a temporary upload file. Please retry the upload.',
                    'name' => 'UPLOAD_ERR_NO_TMP_DIR',
                ],
                UPLOAD_ERR_CANT_WRITE => [
                    'status' => 500,
                    'error' => 'The server could not save the temporary upload file. Please retry the upload.',
                    'name' => 'UPLOAD_ERR_CANT_WRITE',
                ],
                UPLOAD_ERR_EXTENSION => [
                    'status' => 500,
                    'error' => 'The server stopped processing the upload. Please retry the upload.',
                    'name' => 'UPLOAD_ERR_EXTENSION',
                ],
                default => [
                    'status' => 400,
                    'error' => 'The upload failed before it could be processed. Please retry the upload.',
                    'name' => 'UPLOAD_ERR_UNKNOWN',
                ],
            };

            $this->respondWithUploadError(
                $uploadFailure['status'],
                $uploadFailure['error'],
                $failedRules,
                [
                    'code' => $file->getError(),
                    'name' => $uploadFailure['name'],
                ],
            );
        }

        if (in_array('max', $failedRules, true)) {
            $maximumBytes = config('womatcher.max_upload_kilobytes') * 1024;
            $maximumMegabytes = sprintf('%g', $maximumBytes / 1024 / 1024);

            $this->respondWithUploadError(
                413,
                "The upload exceeds the {$maximumMegabytes} MB application limit.",
                $failedRules,
            );
        }

        if (in_array('extensions', $failedRules, true)) {
            $this->respondWithUploadError(
                422,
                'Unsupported file extension. Upload a PDF or XLSX file.',
                $failedRules,
            );
        }

        if (in_array('mimes', $failedRules, true)) {
            $extension = strtolower($file?->getClientOriginalExtension() ?? '');
            $fileType = $extension === 'pdf' ? 'pdf' : 'xlsx';

            $this->respondWithUploadError(
                422,
                $fileType === 'pdf'
                    ? 'The uploaded file is not a valid PDF.'
                    : 'The uploaded file is not a valid XLSX workbook.',
                $failedRules,
                null,
                $fileType,
            );
        }

        if (in_array('uploaded', $failedRules, true) || in_array('file', $failedRules, true)) {
            $this->respondWithUploadError(
                422,
                'The uploaded file could not be validated. Please retry the upload.',
                $failedRules,
            );
        }

        $this->respondWithUploadError(
            $file === null ? 400 : 422,
            $file === null
                ? 'Upload one PDF or XLSX file to extract.'
                : 'The uploaded file could not be validated. Please retry the upload.',
            $failedRules,
        );
    }

    /**
     * @param  array<int, string>  $failedRules
     * @param  array{code: int, name: string}|null  $phpUploadError
     */
    private function respondWithUploadError(
        int $status,
        string $error,
        array $failedRules,
        ?array $phpUploadError = null,
        ?string $fileType = null,
    ): never {
        $diagnostics = [
            'failedRules' => $failedRules,
            'phpUploadError' => $phpUploadError,
        ];

        if ($fileType !== null) {
            $diagnostics = array_merge([
                'fileType' => $fileType,
                'characters' => 0,
                'detectedIdentifiers' => 0,
                'parsedRows' => 0,
                'successfulRows' => 0,
                'partialRows' => 0,
                'rejectedRows' => 1,
                'sampleRejected' => ['MIME type validation failed.'],
                'warnings' => [],
                'development' => [],
            ], $diagnostics);
        }

        throw new HttpResponseException(response()->json([
            'ok' => false,
            'error' => $error,
            'diagnostics' => $diagnostics,
        ], $status));
    }
}
