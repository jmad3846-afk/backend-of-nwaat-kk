<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class RequestTiming
{
    public function handle(Request $request, Closure $next): Response
    {
        $started = hrtime(true);
        $requestId = $request->header('X-Request-ID') ?: bin2hex(random_bytes(8));

        try {
            $response = $next($request);
        } finally {
            $elapsedMs = round((hrtime(true) - $started) / 1_000_000, 1);
            Log::channel('single')->info('api.request', [
                'request_id' => $requestId,
                'method' => $request->method(),
                'path' => $request->path(),
                'status' => isset($response) ? $response->getStatusCode() : 500,
                'duration_ms' => $elapsedMs,
            ]);
        }

        $response->headers->set('X-Request-ID', $requestId);
        $response->headers->set('Server-Timing', 'app;dur='.$elapsedMs);

        return $response;
    }
}
