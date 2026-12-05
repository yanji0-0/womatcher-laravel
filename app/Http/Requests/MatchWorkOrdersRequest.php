<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class MatchWorkOrdersRequest extends FormRequest
{
    private const INTEGER_RECORD_FIELDS = [
        'sourcePage' => true,
        'sourceRow' => true,
        'page' => true,
        'row' => true,
    ];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, string|Closure>>
     */
    public function rules(): array
    {
        $maximumRecords = config('womatcher.max_match_records');
        $maximumDescriptionCharacters = config('womatcher.max_description_characters');
        $stringFieldMaximums = [
            'identifier' => 20,
            'woNumber' => 20,
            'type' => 32,
            'recordType' => 32,
            'aircraftRegistration' => 255,
            'aircraft' => 255,
            'ac' => 255,
            'defectId' => 255,
            'state' => 255,
            'header' => $maximumDescriptionCharacters,
            'text' => $maximumDescriptionCharacters,
            'issueDate' => 64,
            'issueDateOriginal' => 64,
            'issueStation' => 255,
            'closingDate' => 64,
            'closingDateOriginal' => 64,
            'closingSign' => 255,
            'closingStation' => 255,
            'esignDoc' => 255,
            'closedUsingDesktop' => 255,
            'closedUsingAme' => 255,
            'date' => 64,
            'description' => $maximumDescriptionCharacters,
            'ata' => 255,
        ];
        $allowedRecordFields = array_fill_keys([
            ...array_keys($stringFieldMaximums),
            ...array_keys(self::INTEGER_RECORD_FIELDS),
            'valid',
            'reviewReasons',
        ], true);

        return [
            'records' => ['present', 'array', "max:{$maximumRecords}"],
            'records.*' => [
                'bail',
                'array',
                static function (string $attribute, mixed $record, Closure $fail) use ($allowedRecordFields, $stringFieldMaximums): void {
                    if (array_diff_key($record, $allowedRecordFields) !== []) {
                        $fail("The {$attribute} field contains unsupported keys.");

                        return;
                    }

                    foreach ($record as $field => $value) {
                        if ($field === 'valid') {
                            if (! in_array($value, [true, false, 0, 1, '0', '1'], true)) {
                                $fail("The {$attribute}.{$field} field must be a boolean.");

                                return;
                            }

                            continue;
                        }

                        if ($field === 'reviewReasons') {
                            if (! is_array($value) || count($value) > 20) {
                                $fail("The {$attribute}.{$field} field must be an array with no more than 20 items.");

                                return;
                            }

                            foreach ($value as $reason) {
                                if (! is_string($reason) || mb_strlen($reason) > 255) {
                                    $fail("Each {$attribute}.{$field} item must be a string of at most 255 characters.");

                                    return;
                                }
                            }

                            continue;
                        }

                        if ($value === null) {
                            continue;
                        }

                        if (array_key_exists($field, $stringFieldMaximums)) {
                            if (! is_string($value) || mb_strlen($value) > $stringFieldMaximums[$field]) {
                                $fail("The {$attribute}.{$field} field must be a string within its maximum length.");

                                return;
                            }

                            continue;
                        }

                        if (isset(self::INTEGER_RECORD_FIELDS[$field]) && filter_var($value, FILTER_VALIDATE_INT) === false) {
                            $fail("The {$attribute}.{$field} field must be an integer.");

                            return;
                        }
                    }
                },
            ],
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
