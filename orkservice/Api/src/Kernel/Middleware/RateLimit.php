<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\RateLimit\Limiter;

/** Per-principal rate limits and RateLimit-* headers (3.10 position 12; runs after KeyAuth/BearerAuth). */
final class RateLimit implements Middleware
{
    public function __construct(private readonly Limiter $limiter)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        $cost = (int) ($request->route['cost'] ?? 1);
        $headers = $this->limiter->enforce($request->principal, $request->clientIp, $cost);
        $response = $next($request);
        foreach ($headers as $name => $value) {
            if (!isset($response->headers[$name])) {
                $response->headers[$name] = $value;
            }
        }
        return $response;
    }
}
