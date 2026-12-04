<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ExtractionException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ExtractWorkOrdersRequest;
use App\Services\ExtractionService;
use Illuminate\Http\JsonResponse;
use RuntimeException;
use Throwable;

class ExtractionController extends Controller
{
    public function __invoke(ExtractWorkOrdersRequest $request, ExtractionService $extractionService): JsonResponse
    {
        $file = $request->file('file');
        $path = $file->getRealPath();
        $extension = strtolower($file->getClientOriginalExtension());

        try {
            return $this->processFile($path, $extension, $extractionService);
        } finally {
            if (is_string($path) && is_file($path) && ! unlink($path)) {
                report(new RuntimeException('An uploaded temporary file could not be removed after processing.'));
            }
        }
    }

    private function processFile(string|false $path, string $extension, ExtractionService $extractionService): JsonResponse
    {
        if (! is_string($path) || ! is_readable($path)) {
            report(new RuntimeException('The uploaded file is not readable from temporary storage.'));

            return response()->json([
                'ok' => false,
                'error' => 'The uploaded file could not be read from temporary storage. Please retry the upload.',
                'diagnostics' => [
                    'stage' => 'temporary_file',
                    'failedRules' => [],
                    'phpUploadError' => null,
                ],
            ], 500);
        }

        if ($extension === 'pdf' && mime_content_type($path) !== 'application/pdf') {
            return response()->json([
                'ok' => false,
                'error' => 'The uploaded file is not a valid PDF.',
                'diagnostics' => $this->emptyDiagnostics('pdf', ['MIME type validation failed.']),
            ], 422);
        }

        if (
            $extension === 'xlsx'
            && ! in_array(mime_content_type($path), [
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/zip',
                'application/x-zip-compressed',
            ], true)
        ) {
            return response()->json([
                'ok' => false,
                'error' => 'The uploaded file is not a valid XLSX workbook.',
                'diagnostics' => $this->emptyDiagnostics('xlsx', ['MIME type validation failed.']),
            ], 422);
        }

        try {
            [$records, $diagnostics, $preview] = $extension === 'xlsx'
                ? $extractionService->extractXlsx($path)
                : [...$extractionService->extractPdf($path), null];
        } catch (ExtractionException $exception) {
            $response = ['ok' => false, 'error' => $exception->getMessage()];
            if ($exception->diagnostics !== null) {
                $response['diagnostics'] = $exception->diagnostics;

                if ($extension === 'xlsx' && $exception->getMessage() === 'The XLSX workbook could not be read.') {
                    $response['diagnostics']['sampleRejected'] = ['The XLSX workbook content could not be read.'];
                }
            }

            return response()->json($response, $exception->status);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'ok' => false,
                'error' => 'The extraction service encountered an internal error. Check the PHP error log for details.',
            ], 500);
        }

        $records = array_map($this->normalizeRecord(...), $records);
        if ($records === []) {
            $message = $diagnostics['characters'] === 0 && $extension === 'pdf'
                ? 'No text was extracted from this PDF. It may be scanned or image-only and require OCR.'
                : 'Text was extracted, but zero W/O rows matched the expected table structure.';

            return response()->json([
                'ok' => false,
                'error' => $message,
                'diagnostics' => $diagnostics,
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'records' => $records,
            'diagnostics' => $diagnostics,
            'preview' => $preview,
        ]);
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function normalizeRecord(array $record): array
    {
        $woNumber = (string) ($record['woNumber'] ?? $record['identifier'] ?? '');
        $aircraft = (string) ($record['aircraft'] ?? $record['ac'] ?? '');

        return array_merge([
            'woNumber' => $woNumber,
            'identifier' => $woNumber,
            'date' => '',
            'description' => '',
            'closingSign' => '',
            'closingStation' => '',
            'aircraft' => $aircraft,
            'ac' => $aircraft,
            'ata' => '',
        ], $record, [
            'woNumber' => $woNumber,
            'identifier' => $woNumber,
            'aircraft' => $aircraft,
            'ac' => $aircraft,
        ]);
    }

    /**
     * @param  array<int, string>  $rejected
     * @return array<string, mixed>
     */
    private function emptyDiagnostics(string $fileType, array $rejected): array
    {
        return [
            'fileType' => $fileType,
            'characters' => 0,
            'detectedIdentifiers' => 0,
            'parsedRows' => 0,
            'successfulRows' => 0,
            'partialRows' => 0,
            'rejectedRows' => count($rejected),
            'sampleRejected' => array_slice($rejected, 0, 5),
            'warnings' => [],
            'development' => [],
        ];
    }
}
