<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class MatchWorkOrdersRequest extends FormRequest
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
        $maximumRecords = config('womatcher.max_match_records');
        $maximumDescriptionCharacters = config('womatcher.max_description_characters');

        return [
            'records' => ['present', 'array', "max:{$maximumRecords}"],
            'records.*' => ['array:identifier,woNumber,type,date,description,closingSign,closingStation,aircraft,ac,ata,page,row,valid,reviewReasons'],
            'records.*.identifier' => ['sometimes', 'nullable', 'string', 'max:20'],
            'records.*.woNumber' => ['sometimes', 'nullable', 'string', 'max:20'],
            'records.*.type' => ['sometimes', 'nullable', 'string', 'max:32'],
            'records.*.date' => ['sometimes', 'nullable', 'string', 'max:64'],
            'records.*.description' => ['sometimes', 'nullable', 'string', "max:{$maximumDescriptionCharacters}"],
            'records.*.closingSign' => ['sometimes', 'nullable', 'string', 'max:255'],
            'records.*.closingStation' => ['sometimes', 'nullable', 'string', 'max:255'],
            'records.*.aircraft' => ['sometimes', 'nullable', 'string', 'max:255'],
            'records.*.ac' => ['sometimes', 'nullable', 'string', 'max:255'],
            'records.*.ata' => ['sometimes', 'nullable', 'string', 'max:255'],
            'records.*.page' => ['sometimes', 'nullable', 'integer'],
            'records.*.row' => ['sometimes', 'nullable', 'integer'],
            'records.*.valid' => ['sometimes', 'boolean'],
            'records.*.reviewReasons' => ['sometimes', 'array', 'max:20'],
            'records.*.reviewReasons.*' => ['string', 'max:255'],
        ];
    }

    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(response()->json([
            'ok' => false,
            'error' => 'No extracted records were supplied.',
        ], 400));
    }
}
