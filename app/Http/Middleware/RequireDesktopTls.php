<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireDesktopTls
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isSecure()) {
            return response()->json(['message' => 'A verified HTTPS connection is required.'], 426)
                ->header('Cache-Control', 'no-store, private');
        }

        return $next($request);
    }
}
