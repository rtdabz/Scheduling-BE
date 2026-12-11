<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RejectUnavailableDemo
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($status = config('demo.http_status')) {
            return response()->json([
                'message' => $status === 404 ? 'Demo access is disabled.' : 'Demo access is temporarily unavailable.',
            ], $status)->header('Cache-Control', 'no-store');
        }

        return $next($request);
    }
}
