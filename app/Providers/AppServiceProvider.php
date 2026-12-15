<?php

namespace App\Providers;

use App\Services\AcceptanceDatasetLock;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(AcceptanceDatasetLock::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('login', function (Request $request): array {
            $email = $request->input('email');
            $email = is_string($email) ? Str::lower($email) : '';
            $ipAddress = $request->ip();

            return [
                Limit::perMinute(5)->by(Str::transliterate($email.'|'.$ipAddress)),
                Limit::perMinute(30)->by((string) $ipAddress),
            ];
        });

        RateLimiter::for('work-order-processing', function (Request $request): Limit {
            return Limit::perMinute(config('womatcher.processing_requests_per_minute'))
                ->by($request->ip())
                ->response(fn (Request $request, array $headers) => response()->json([
                    'ok' => false,
                    'error' => 'Too many processing requests. Please wait before trying again.',
                ], 429, $headers));
        });

        RateLimiter::for('acceptance-processing', function (Request $request): Limit {
            return Limit::perMinute(config('acceptance.processing_requests_per_minute'))
                ->by('acceptance:'.($request->user()?->id ?? $request->ip()))
                ->response(fn (Request $request, array $headers) => response()->json(['ok' => false, 'error' => 'Too many workbook requests. Please wait before trying again.'], 429, $headers));
        });
    }
}
