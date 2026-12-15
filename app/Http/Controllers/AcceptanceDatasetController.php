<?php

namespace App\Http\Controllers;

use App\Services\AcceptanceDatasetService;
use App\Services\AcceptanceMatchingService;
use App\Services\AcceptanceWorkbookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class AcceptanceDatasetController extends Controller
{
    public function store(Request $request, AcceptanceDatasetService $datasets, AcceptanceWorkbookService $workbooks, AcceptanceMatchingService $matching): JsonResponse
    {
        if (! $request->session()->get('acceptance.validated', false)) {
            return response()->json(['ok' => false, 'error' => 'Validate the workbook mapping before extraction.'], 422);
        }
        $configuration = $request->session()->get('acceptance.configuration');
        $stored = $request->session()->get('acceptance.workbooks', []);
        if (! is_array($configuration)) {
            return response()->json(['ok' => false, 'error' => 'The validated mapping configuration is unavailable.'], 422);
        }
        try {
            foreach (['aim', 'etl'] as $role) {
                $workbook = collect($stored)->first(fn (array $item): bool => $item['id'] === $configuration[$role]['workbook_id'] && $item['owner_id'] === $request->user()->id);
                if (! is_array($workbook)) {
                    throw new InvalidArgumentException('A configured workbook is unavailable. Upload and validate it again.');
                }$workbooks->assertAvailable($workbook);
                $inspection = $workbooks->inspect($workbook, $configuration[$role]['worksheet_id'], $role, $configuration[$role]['header_row']);
                $available = array_column($inspection['columns'], 'reference');
                foreach ($configuration[$role]['columns'] as $column) {
                    if (! in_array($column, $available, true)) {
                        throw new InvalidArgumentException('A configured source column is stale. Validate the mapping again.');
                    }
                }
            }
            $existing = $request->session()->get('acceptance.dataset');
            $dataset = null;
            $extract = function () use (&$dataset, $datasets, $configuration, $stored, $request, $existing): void {
                $replacement = $datasets->extract($configuration, $stored, (int) $request->user()->id);
                if (is_array($existing)) {
                    $datasets->deleteUnlocked($existing);
                }
                $request->session()->put('acceptance.dataset', $replacement);
                $dataset = $replacement;
            };
            if (is_array($existing)) {
                $matching->destructiveAction($existing, 'reextract_dataset', (array) $request->input('acknowledgement', []), $extract, hash('sha256', json_encode($configuration, JSON_THROW_ON_ERROR)));
            } else {
                $extract();
            }

            return response()->json(['ok' => true, 'dataset' => [...collect($dataset)->except(['storage_path', 'owner_id'])->all(), 'workspace_id' => 'acceptance:'.$dataset['owner_id']]]);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], 422);
        } catch (RuntimeException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], 409);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['ok' => false, 'error' => 'Dataset extraction failed safely. Review the workbook and try again.'], 500);
        }
    }

    public function index(Request $request, string $dataset, AcceptanceDatasetService $datasets): JsonResponse
    {
        $metadata = $this->owned($request, $dataset);
        if ($metadata === null) {
            return response()->json(['ok' => false, 'error' => 'The dataset is unavailable.'], 404);
        }
        $validated = $request->validate(['role' => ['required', 'in:aim,etl'], 'page' => ['nullable', 'integer', 'min:1'], 'search' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'in:all,valid,warning,invalid'], 'duplicate' => ['nullable', 'in:all,yes,no']]);
        try {
            return response()->json(['ok' => true, 'records' => $datasets->records($metadata, $validated['role'], (int) ($validated['page'] ?? 1), (string) ($validated['search'] ?? ''), (string) ($validated['status'] ?? 'all'), (string) ($validated['duplicate'] ?? 'all'))]);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], 410);
        }
    }

    public function show(Request $request, string $dataset, string $record, AcceptanceDatasetService $datasets): JsonResponse
    {
        $metadata = $this->owned($request, $dataset);
        if ($metadata === null) {
            return response()->json(['ok' => false, 'error' => 'The dataset is unavailable.'], 404);
        }$item = $datasets->record($metadata, $record);

        return $item ? response()->json(['ok' => true, 'record' => $item]) : response()->json(['ok' => false, 'error' => 'The record is unavailable.'], 404);
    }

    public function destroy(Request $request, string $dataset, AcceptanceDatasetService $datasets, AcceptanceMatchingService $matching): JsonResponse
    {
        $metadata = $this->owned($request, $dataset);
        if ($metadata === null) {
            return response()->json(['ok' => false, 'error' => 'The dataset is unavailable.'], 404);
        }
        try {
            $matching->destructiveAction($metadata, 'delete_dataset', (array) $request->input('acknowledgement', []), function () use ($datasets, $metadata, $request): void {
                $datasets->deleteUnlocked($metadata);
                $request->session()->forget('acceptance.dataset');
            });
        } catch (RuntimeException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], 409);
        }

        return response()->json(['ok' => true]);
    }

    private function owned(Request $request, string $identifier): ?array
    {
        $dataset = $request->session()->get('acceptance.dataset');

        return is_array($dataset) && $dataset['id'] === $identifier && $dataset['owner_id'] === $request->user()->id ? $dataset : null;
    }
}
