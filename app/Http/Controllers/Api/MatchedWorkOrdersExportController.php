<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\MatchedWorkOrdersExportRequest;
use App\Services\MatchedWorkOrdersExportService;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MatchedWorkOrdersExportController extends Controller
{
    public function __invoke(
        MatchedWorkOrdersExportRequest $request,
        MatchedWorkOrdersExportService $exportService
    ): StreamedResponse {
        $spreadsheet = $exportService->createSpreadsheet($request->validated('rows'));

        return response()->streamDownload(static function () use ($spreadsheet): void {
            try {
                (new Xlsx($spreadsheet))->save('php://output');
            } finally {
                $spreadsheet->disconnectWorksheets();
            }
        }, 'matched-work-order-pairs.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
