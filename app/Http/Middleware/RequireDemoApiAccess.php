<?php

namespace App\Http\Middleware;

use App\Support\DemoRuntime;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireDemoApiAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($status = config('demo.http_status')) {
            abort($status, $status === 404 ? 'Demo access is disabled.' : 'Demo access is temporarily unavailable.');
        }

        if (DemoRuntime::active()) {
            $route = $request->route();
            abort_unless($route && (in_array($route->getName(), ['demo.workspaces', 'demo.session', 'departments.logo'], true)
                || in_array('auth:sanctum', $route->gatherMiddleware(), true)), 404);
        }

        return $next($request);
    }
}
