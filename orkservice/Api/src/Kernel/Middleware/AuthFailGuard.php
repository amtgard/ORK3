<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\RateLimit\Limiter;

/**
 * Failed-authentication bucket (30/min per IP, 3.10 position 9). Checked before any
 * key or token lookup so guessing costs no database work; every 401 produced by the
 * layers inside it (as a Problem or as a Response) counts as one failure.
 */
final class AuthFailGuard implements Middleware
{
    public function __construct(private readonly Limiter $limiter)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        // A request without a credential cannot be guessing one: skip the bucket entirely.
        if (($request->headers['authorization'] ?? '') === '' && ($request->headers['x-ork-key'] ?? '') === '') {
            return $next($request);
        }
        $this->limiter->authFailGate($request->clientIp);
        try {
            $response = $next($request);
        } catch (Problem $p) {
            if ($p->status === 401) {
                $this->limiter->authFailed($request->clientIp);
            }
            throw $p;
        }
        if ($response->status === 401) {
            $this->limiter->authFailed($request->clientIp);
        }
        return $response;
    }
}
