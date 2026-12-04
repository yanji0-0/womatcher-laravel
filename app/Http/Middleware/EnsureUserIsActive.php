<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActive
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->is_active !== true) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->is('api/*')) {
                return response()->json([
                    'ok' => false,
                    'error' => 'Unauthenticated.',
                ], 401);
            }

            return redirect()->route('login')->withErrors([
                'email' => 'Your account is inactive. Contact an administrator.',
            ]);
        }

        return $next($request);
    }
}
