<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MatchedWorkOrdersExportRequest extends FormRequest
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

        return [
            'rows' => ['present', 'array', "max:{$maximumRecords}"],
            'rows.*' => ['required', 'array:sequence,elb,aircraftRegistration,defectId,closingDate,closingStation,state,esignDoc'],
            'rows.*.sequence' => ['required', 'string', 'regex:/^\d{7}$/'],
            'rows.*.elb' => ['required', 'string', 'regex:/^\d{9}$/'],
            'rows.*.aircraftRegistration' => ['present', 'nullable', 'string', 'max:255'],
            'rows.*.defectId' => ['present', 'nullable', 'string', 'max:255'],
            'rows.*.closingDate' => ['present', 'nullable', 'string', 'max:64'],
            'rows.*.closingStation' => ['present', 'nullable', 'string', 'max:255'],
            'rows.*.state' => ['present', 'nullable', 'string', 'max:255'],
            'rows.*.esignDoc' => ['present', 'nullable', 'string', 'max:255'],
        ];
    }
}
