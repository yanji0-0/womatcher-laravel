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
            'records.*' => ['array:identifier,woNumber,type,recordType,aircraftRegistration,aircraft,ac,defectId,state,header,text,issueDate,issueDateOriginal,issueStation,closingDate,closingDateOriginal,closingSign,closingStation,esignDoc,closedUsingDesktop,closedUsingAme,date,description,ata,sourcePage,sourceRow,page,row,valid,reviewReasons'],
            'records.*.identifier' => ['sometimes', 'nullable', 'string', 'max:20'],
            'records.*.woNumber' => ['sometimes', 'nullable', 'string', 'max:20'],
            'records.*.type' => ['sometimes', 'nullable', 'string', 'max:32'],
            'records.*.recordType' => ['sometimes', 'nullable', 'string', 'max:32'],
            'records.*.aircraftRegistration' => ['sometimes', 'nullable', 'string', 'max:255'],
            'records.*.defectId' => ['sometimes', 'nullable', 'string', 'max:255'],
            'records.*.state' => ['sometimes', 'nullable', 'string', 'max:255'],
            'records.*.header' => ['sometimes', 'nullable', 'string', "max:{$maximumDescriptionCharacters}"],
            'records.*.text' => ['sometimes', 'nullable', 'string', "max:{$maximumDescriptionCharacters}"],
            'records.*.issueDate' => ['sometimes', 'nullable', 'string', 'max:64'],
            'records.*.issueDateOriginal' => ['sometimes', 'nullable', 'string', 'max:64'],
            'records.*.issueStation' => ['sometimes', 'nullable', 'string', 'max:255'],
            'records.*.closingDate' => ['sometimes', 'nullable', 'string', 'max:64'],
            'records.*.closingDateOriginal' => ['sometimes', 'nullable', 'string', 'max:64'],
            'records.*.date' => ['sometimes', 'nullable', 'string', 'max:64'],
            'records.*.description' => ['sometimes', 'nullable', 'string', "max:{$maximumDescriptionCharacters}"],
            'records.*.closingSign' => ['sometimes', 'nullable', 'string', 'max:255'],
            'records.*.closingStation' => ['sometimes', 'nullable', 'string', 'max:255'],
            'records.*.aircraft' => ['sometimes', 'nullable', 'string', 'max:255'],
            'records.*.ac' => ['sometimes', 'nullable', 'string', 'max:255'],
            'records.*.esignDoc' => ['sometimes', 'nullable', 'string', 'max:255'],
            'records.*.closedUsingDesktop' => ['sometimes', 'nullable', 'string', 'max:255'],
            'records.*.closedUsingAme' => ['sometimes', 'nullable', 'string', 'max:255'],
            'records.*.ata' => ['sometimes', 'nullable', 'string', 'max:255'],
            'records.*.sourcePage' => ['sometimes', 'nullable', 'integer'],
            'records.*.sourceRow' => ['sometimes', 'nullable', 'integer'],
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
