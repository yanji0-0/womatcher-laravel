<?php

namespace App\Http\Controllers;

use App\Http\Requests\InspectAcceptanceWorkbookRequest;
use App\Http\Requests\StoreAcceptanceWorkbookRequest;
use App\Services\AcceptanceDatasetService;
use App\Services\AcceptanceMatchingService;
use App\Services\AcceptanceWorkbookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

class AcceptanceWorkbookController extends Controller
{
    public function store(StoreAcceptanceWorkbookRequest $request, AcceptanceWorkbookService $service, AcceptanceDatasetService $datasets, AcceptanceMatchingService $matching): JsonResponse
    {
        $slot = $request->string('slot')->toString();
        $mode = $request->string('upload_mode')->toString();
        if (($mode === 'separate' && $slot === 'combined') || ($mode === 'workbook' && $slot !== 'combined')) {
            return response()->json(['ok' => false, 'error' => 'The workbook slot does not match the selected upload mode.'], 422);
        }
        $workbooks = $request->session()->get('acceptance.workbooks', []);
        try {
            $workbook = $service->store($request->file('file'), (int) $request->user()->id);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], 422);
        }
        $replaced = $workbooks[$slot] ?? null;
        $publish = function () use ($request, $service, $datasets, $workbooks, $workbook, $replaced, $slot): void {
            $published = $workbooks;
            $published[$slot] = $workbook;
            $request->session()->put('acceptance.workbooks', $published);
            if (is_array($replaced)) {
                $service->delete($replaced);
            }
            if ($dataset = $request->session()->get('acceptance.dataset')) {
                $datasets->deleteUnlocked($dataset);
            }
            $request->session()->forget(['acceptance.configuration', 'acceptance.validated', 'acceptance.dataset']);
        };
        try {
            if ($dataset = $request->session()->get('acceptance.dataset')) {
                $matching->destructiveAction($dataset, "replace_workbook:{$slot}", (array) $request->input('acknowledgement', []), $publish);
            } else {
                $publish();
            }
        } catch (RuntimeException $exception) {
            $service->delete($workbook);

            return response()->json(['ok' => false, 'error' => $exception->getMessage()], 409);
        }

        return response()->json(['ok' => true, 'workbook' => $this->publicWorkbook($workbook), 'suggestions' => $this->worksheetSuggestions($workbook, $slot)]);
    }

    public function inspect(InspectAcceptanceWorkbookRequest $request, string $workbook, AcceptanceWorkbookService $service): JsonResponse
    {
        $metadata = $this->ownedWorkbook($request, $workbook);
        if ($metadata === null) {
            return response()->json(['ok' => false, 'error' => 'The workbook is unavailable or does not belong to this workflow.'], 404);
        }
        try {
            $inspection = $service->inspect($metadata, $request->string('worksheet_id')->toString(), $request->string('role')->toString(), $request->integer('header_row') ?: null);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'inspection' => $inspection]);
    }

    public function destroy(Request $request, string $workbook, AcceptanceWorkbookService $service, AcceptanceDatasetService $datasets, AcceptanceMatchingService $matching): JsonResponse
    {
        $workbooks = $request->session()->get('acceptance.workbooks', []);
        $slot = collect($workbooks)->search(fn (array $item): bool => $item['id'] === $workbook && $item['owner_id'] === $request->user()->id);
        if ($slot === false) {
            return response()->json(['ok' => false, 'error' => 'The workbook is unavailable or does not belong to this workflow.'], 404);
        }
        $remove = function () use ($service, $datasets, $request, $workbooks, $slot): void {
            $service->delete($workbooks[$slot]);
            $remaining = $workbooks;
            unset($remaining[$slot]);
            $request->session()->put('acceptance.workbooks', $remaining);
            if ($dataset = $request->session()->get('acceptance.dataset')) {
                $datasets->deleteUnlocked($dataset);
            }
            $request->session()->forget(['acceptance.configuration', 'acceptance.validated', 'acceptance.dataset']);
        };
        try {
            if ($dataset = $request->session()->get('acceptance.dataset')) {
                $matching->destructiveAction($dataset, "remove_workbook:{$slot}", (array) $request->input('acknowledgement', []), $remove);
            } else {
                $remove();
            }
        } catch (RuntimeException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], 409);
        }

        return response()->json(['ok' => true]);
    }

    public function reset(Request $request, AcceptanceWorkbookService $service, AcceptanceDatasetService $datasets, AcceptanceMatchingService $matching): JsonResponse
    {
        $reset = function () use ($request, $service, $datasets): void {
            foreach ($request->session()->get('acceptance.workbooks', []) as $workbook) {
                $service->delete($workbook);
            }
            if ($dataset = $request->session()->get('acceptance.dataset')) {
                $datasets->deleteUnlocked($dataset);
            }
            $request->session()->forget('acceptance');
        };
        try {
            if ($dataset = $request->session()->get('acceptance.dataset')) {
                $matching->destructiveAction($dataset, 'reset_workspace', (array) $request->input('acknowledgement', []), $reset);
            } else {
                $reset();
            }
        } catch (RuntimeException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], 409);
        }

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed>|null */
    private function ownedWorkbook(Request $request, string $identifier): ?array
    {
        return collect($request->session()->get('acceptance.workbooks', []))->first(fn (array $item): bool => hash_equals($item['id'], $identifier) && $item['owner_id'] === $request->user()->id);
    }

    /** @param array<string, mixed> $workbook @return array<string, mixed> */
    private function publicWorkbook(array $workbook): array
    {
        return collect($workbook)->only(['id', 'original_name', 'size', 'expires_at', 'worksheets'])->all();
    }

    /** @param array<string, mixed> $workbook @return array<string, string|null> */
    private function worksheetSuggestions(array $workbook, string $slot): array
    {
        $suggest = function (string $role) use ($workbook): ?string {
            $expected = $role === 'aim' ? 'AIM_Flight Number' : 'ETL_Flight Number';
            $visibleWorksheets = collect($workbook['worksheets'])->where('visibility', 'visible');
            $exact = $visibleWorksheets->firstWhere('name', $expected);
            if ($exact) {
                return $exact['id'];
            }
            $normalized = fn (string $value): string => mb_strtolower(preg_replace('/\s+/', ' ', trim($value)) ?? $value);
            $matches = $visibleWorksheets->filter(fn (array $sheet): bool => $normalized($sheet['name']) === $normalized($expected) || str_contains($normalized($sheet['name']), $role));
            if ($matches->count() === 1) {
                return $matches->first()['id'];
            }
            if ($visibleWorksheets->count() === 1) {
                return $visibleWorksheets->first()['id'];
            }

            return null;
        };

        return $slot === 'combined' ? ['aim' => $suggest('aim'), 'etl' => $suggest('etl')] : [$slot => $suggest($slot)];
    }
}
