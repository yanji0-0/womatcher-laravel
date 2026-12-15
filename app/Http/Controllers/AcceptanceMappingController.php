<?php

namespace App\Http\Controllers;

use App\Http\Requests\ValidateAcceptanceMappingRequest;
use App\Services\AcceptanceDatasetService;
use App\Services\AcceptanceMappingService;
use App\Services\AcceptanceMatchingService;
use App\Services\AcceptanceWorkbookService;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use RuntimeException;

class AcceptanceMappingController extends Controller
{
    public function __invoke(ValidateAcceptanceMappingRequest $request, AcceptanceWorkbookService $workbooks, AcceptanceMappingService $mappings, AcceptanceDatasetService $datasets, AcceptanceMatchingService $matching): JsonResponse
    {
        $configuration = $request->validated();
        $stored = $request->session()->get('acceptance.workbooks', []);
        $errors = [];
        $inspections = [];
        foreach (['aim', 'etl'] as $role) {
            $source = collect($stored)->first(fn (array $item): bool => $item['id'] === $configuration[$role]['workbook_id'] && $item['owner_id'] === $request->user()->id);
            if (! $source) {
                $errors["{$role}.workbook_id"][] = 'The workbook is unavailable, expired, or belongs to another workflow.';

                continue;
            }
            try {
                $inspections[$role] = $workbooks->inspect($source, $configuration[$role]['worksheet_id'], $role, $configuration[$role]['header_row']);
                $available = array_column($inspections[$role]['columns'], 'reference');
                $errors = array_merge($errors, $mappings->validate($role, $configuration[$role]['columns'], $available));
            } catch (InvalidArgumentException $exception) {
                $errors["{$role}.worksheet_id"][] = $exception->getMessage();
            }
        }
        if ($configuration['upload_mode'] === 'workbook' && $configuration['aim']['workbook_id'] === $configuration['etl']['workbook_id'] && $configuration['aim']['worksheet_id'] === $configuration['etl']['worksheet_id']) {
            $errors['etl.worksheet_id'][] = 'AIM and ETL must use different worksheets in single-workbook mode.';
        }
        if ($errors !== []) {
            return response()->json(['ok' => false, 'error' => 'Resolve the mapping errors before continuing.', 'errors' => $errors], 422);
        }
        $acknowledgement = (array) ($configuration['acknowledgement'] ?? []);
        unset($configuration['acknowledgement']);
        $publish = function () use ($request, $datasets, $configuration): void {
            if ($dataset = $request->session()->get('acceptance.dataset')) {
                $datasets->deleteUnlocked($dataset);
            }
            $request->session()->forget('acceptance.dataset');
            $request->session()->put('acceptance.configuration', $configuration);
            $request->session()->put('acceptance.validated', true);
        };
        try {
            if ($dataset = $request->session()->get('acceptance.dataset')) {
                $targetRevision = hash('sha256', json_encode($configuration, JSON_THROW_ON_ERROR));
                $matching->destructiveAction($dataset, 'change_mapping', $acknowledgement, $publish, $targetRevision);
            } else {
                $publish();
            }
        } catch (RuntimeException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], 409);
        }

        return response()->json(['ok' => true, 'message' => 'Upload and column mapping validated.', 'configuration' => $configuration]);
    }
}
