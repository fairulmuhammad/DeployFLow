<?php

declare(strict_types=1);

namespace App\Http\Controllers\Observability;

use App\Domain\Observability\MetricsService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /metrics — Prometheus text exposition (DF-032).
 *
 * Gate (fail-closed, DF-032 review): serves only when
 * deployflow.metrics.enabled AND a token of at least 16 chars is
 * configured; the Bearer token is then always required (401 on
 * mismatch). Disabled or misconfigured (missing/short token) is
 * indistinguishable from the outside: 404. There is deliberately
 * no environment-name exemption — "local" is not loopback (the app
 * port may be published beyond the host).
 */
final class MetricsController
{
    private const int MIN_TOKEN_LENGTH = 16;

    public function __invoke(Request $request, MetricsService $metrics): Response
    {
        $token = config('deployflow.metrics.token');

        if (! (bool) config('deployflow.metrics.enabled', false)
            || ! is_string($token)
            || mb_strlen($token) < self::MIN_TOKEN_LENGTH) {
            abort(404);
        }

        if (! hash_equals($token, (string) ($request->bearerToken() ?? ''))) {
            abort(401);
        }

        return response($metrics->render(), 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
