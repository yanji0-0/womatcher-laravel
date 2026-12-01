<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\MatchWorkOrdersRequest;
use App\Services\MatchingService;
use Illuminate\Http\JsonResponse;
use Throwable;

class MatchingController extends Controller
{
    public function __invoke(MatchWorkOrdersRequest $request, MatchingService $matchingService): JsonResponse
    {
        try {
            $result = $matchingService->matchRecordsDetailed($request->validated('records'));
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'ok' => false,
                'error' => 'The matching service encountered an internal error. Check the PHP error log for details.',
            ], 500);
        }

        return response()->json([
            'ok' => true,
            'matches' => $result['matches'],
            'performance' => $result['performance'],
        ]);
    }
}
