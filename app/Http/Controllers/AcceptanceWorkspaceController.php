<?php

namespace App\Http\Controllers;

use App\Services\AcceptanceDatasetLock;
use App\Services\AcceptanceDatasetService;
use App\Services\AcceptanceMatchingService;
use App\Services\AcceptanceWorkbookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

class AcceptanceWorkspaceController extends Controller
{
    public function __invoke(
        Request $request,
        AcceptanceWorkbookService $workbookService,
        AcceptanceDatasetService $datasetService,
        AcceptanceMatchingService $matchingService,
        AcceptanceDatasetLock $lifecycleLock,
    ): JsonResponse {
        $ownerId = (int) $request->user()->id;
        $dataset = $request->session()->get('acceptance.dataset');

        $snapshot = fn (): array => $this->snapshot($request, $ownerId, $workbookService, $matchingService);

        try {
            return response()->json(['ok' => true, 'workspace' => is_array($dataset)
                ? $lifecycleLock->exclusive($dataset, $snapshot)
                : $snapshot()]);
        } catch (InvalidArgumentException $exception) {
            if (is_array($dataset) && (int) ($dataset['owner_id'] ?? 0) === $ownerId) {
                $lifecycleLock->exclusive($dataset, function () use ($request, $datasetService, $dataset): void {
                    $datasetService->deleteUnlocked($dataset);
                    $request->session()->forget('acceptance.dataset');
                });
            }

            return response()->json([
                'ok' => true,
                'workspace' => [...$snapshot(), 'recovery' => [
                    'code' => 'dataset_unavailable',
                    'message' => 'The previous temporary dataset expired or is unavailable. Extract the validated workbooks again.',
                ]],
            ]);
        } catch (RuntimeException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], 409);
        }
    }

    /** @return array<string, mixed> */
    private function snapshot(Request $request, int $ownerId, AcceptanceWorkbookService $workbookService, AcceptanceMatchingService $matchingService): array
    {
        $storedWorkbooks = $request->session()->get('acceptance.workbooks', []);
        $workbooks = [];
        $recovery = null;
        foreach (is_array($storedWorkbooks) ? $storedWorkbooks : [] as $slot => $workbook) {
            if (! is_array($workbook) || (int) ($workbook['owner_id'] ?? 0) !== $ownerId) {
                continue;
            }
            try {
                $workbookService->assertAvailable($workbook);
            } catch (InvalidArgumentException) {
                $recovery = [
                    'code' => 'workbook_unavailable',
                    'message' => 'A previous temporary workbook expired or is unavailable. Upload the source workbook again.',
                ];

                continue;
            }
            $workbooks[$slot] = collect($workbook)->only(['id', 'original_name', 'size', 'expires_at', 'worksheets'])->all();
        }

        $configuration = $request->session()->get('acceptance.configuration');
        $configuredWorkbookIds = is_array($configuration) ? array_filter(array_map(fn (string $role): mixed => $configuration[$role]['workbook_id'] ?? null, ['aim', 'etl'])) : [];
        $validated = $request->session()->get('acceptance.validated', false) === true
            && is_array($configuration)
            && collect($configuredWorkbookIds)->every(fn (string $identifier): bool => collect($workbooks)->contains(fn (array $workbook): bool => $workbook['id'] === $identifier));
        $dataset = $request->session()->get('acceptance.dataset');
        if (! is_array($dataset) || (int) ($dataset['owner_id'] ?? 0) !== $ownerId) {
            $dataset = null;
        }
        if ($dataset !== null && $recovery !== null) {
            throw new InvalidArgumentException($recovery['message']);
        }
        $matching = $dataset === null ? null : $matchingService->summary($dataset);
        $mode = is_array($configuration) ? ($configuration['upload_mode'] ?? null) : null;
        $mode ??= array_key_exists('combined', $workbooks) ? 'workbook' : 'separate';
        $stage = $matching !== null ? 'matched' : ($dataset !== null ? 'extracted' : ($validated ? 'mapped' : ($workbooks !== [] ? 'uploaded' : 'empty')));

        return [
            'workspace_id' => 'acceptance:'.$ownerId,
            'stage' => $stage,
            'upload_mode' => $mode,
            'workbooks' => $workbooks,
            'configuration' => $validated ? $configuration : null,
            'mapping_validated' => $validated,
            'dataset' => $dataset === null ? null : collect($dataset)->only(['id', 'source_revision', 'created_at', 'expires_at', 'summaries', 'duration_ms'])->all(),
            'matching' => $matching,
            'recovery' => $recovery,
        ];
    }
}
