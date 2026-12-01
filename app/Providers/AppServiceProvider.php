<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('work-order-processing', function (Request $request): Limit {
            return Limit::perMinute(config('womatcher.processing_requests_per_minute'))
                ->by($request->ip())
                ->response(fn (Request $request, array $headers) => response()->json([
                    'ok' => false,
                    'error' => 'Too many processing requests. Please wait before trying again.',
                ], 429, $headers));
        });
    }
}
