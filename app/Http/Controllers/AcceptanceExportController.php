<?php

namespace App\Http\Controllers;

use App\Services\AcceptanceExportReadinessService;
use App\Services\AcceptanceXlsxExportService;
use Illuminate\Http\Request;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AcceptanceExportController extends Controller
{
    public function __invoke(Request $request, string $dataset, AcceptanceExportReadinessService $readiness, AcceptanceXlsxExportService $exporter): StreamedResponse|JsonResponse
    {
        $metadata = $request->session()->get('acceptance.dataset');
        if (! is_array($metadata) || $metadata['id'] !== $dataset || $metadata['owner_id'] !== $request->user()->id) {
            return response()->json(['ok' => false, 'error' => 'The dataset is unavailable.'], 404);
        }

        try {
            $snapshot = $readiness->snapshot($metadata);
            if ($snapshot['total'] < 1) {
                return response()->json(['ok' => false, 'error' => 'There are no matched Acceptance records to export.'], 422);
            }
        } catch (InvalidArgumentException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], 410);
        } catch (RuntimeException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], 409);
        }

        try {
            $spreadsheet = $exporter->createSpreadsheet($snapshot['data']);
        } catch (Throwable) {
            return response()->json(['ok' => false, 'error' => 'The Acceptance export could not be generated.'], 500);
        }

        return response()->streamDownload(static function () use ($spreadsheet): void {
            try {
                (new Xlsx($spreadsheet))->save('php://output');
            } finally {
                $spreadsheet->disconnectWorksheets();
            }
        }, 'acceptance-matches.xlsx', [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
