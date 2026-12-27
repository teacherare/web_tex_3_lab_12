<?php

namespace App\Http\Middleware;

use App\Services\SystemHealthTelemetry;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class MeasurePublicRequests
{
    private const ROUTES = ['home', 'edu', 'exp', 'pub', 'teach', 'stud', 'other', 'conn'];

    public function __construct(private SystemHealthTelemetry $telemetry) {}

    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(self::class, hrtime(true));

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $started = $request->attributes->get(self::class);

        if ($started === null || ! $request->isMethod('GET') || ! $request->routeIs(...self::ROUTES)) {
            return;
        }

        $this->telemetry->record([
            'requests' => 1,
            'duration_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
            'server_errors' => (int) $response->isServerError(),
        ]);
    }
}
