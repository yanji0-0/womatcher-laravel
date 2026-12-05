<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class ProcessingDiagnostics
{
    private const SLOW_REQUEST_THRESHOLD_MILLISECONDS = 5000;

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $started = hrtime(true);
        $status = null;

        try {
            $response = $next($request);
            $status = $response->getStatusCode();

            return $response;
        } finally {
            $durationMilliseconds = round((hrtime(true) - $started) / 1e6, 1);

            if ($status === null || $status >= 500 || $durationMilliseconds >= self::SLOW_REQUEST_THRESHOLD_MILLISECONDS) {
                Log::warning('Work order matching request was slow or unsuccessful.', [
                    'status' => $status,
                    'duration_ms' => $durationMilliseconds,
                    'peak_memory_bytes' => memory_get_peak_usage(true),
                ]);
            }
        }
    }
}
