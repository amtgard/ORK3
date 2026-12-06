<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\RateLimit\Limiter;

/** Per-principal rate limits and RateLimit-* headers (3.10 position 12; runs after KeyAuth/BearerAuth). */
final class RateLimit implements Middleware
{
    /** @var callable|null fn(Request $request, int $routeCost): int  the cost actually charged */
    private $costFor;

    /** @param callable|null $costFor lets the kernel raise the cost (anonymous person-level reads, R-44) */
    public function __construct(private readonly Limiter $limiter, ?callable $costFor = null)
    {
        $this->costFor = $costFor;
    }

    public function handle(Request $request, callable $next): Response
    {
        $cost = (int) ($request->route['cost'] ?? 1);
        if ($this->costFor !== null) {
            $cost = (int) ($this->costFor)($request, $cost);
        }
        $headers = $this->limiter->enforce($request->principal, $request->clientIp, $cost);
        $request->rateCharged = true;
        try {
            $response = $next($request);
        } catch (Problem $p) {
            // An error raised after the charge (403, 409, 503 busy ...) still tells the caller where they stand.
            throw new Problem($p->status, $p->errorCode, $p->getMessage(), $p->detail, $p->errors, $p->headers + $headers);
        }
        foreach ($headers as $name => $value) {
            if (!isset($response->headers[$name])) {
                $response->headers[$name] = $value;
            }
        }
        return $response;
    }
}
