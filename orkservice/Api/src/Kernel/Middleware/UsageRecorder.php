<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/**
 * 3.10 layer 2: one ork_api_usage upsert per call (UTC day, like the rate limiter), in a `finally`, so a
 * 401 from KeyAuth, a 429 and the 500 ErrorBoundary renders are all counted. A 429 is counted in
 * limited_429 only (never also in errors_4xx): error-rate maths adds the columns. Never throws.
 */
final class UsageRecorder implements Middleware
{
    public const API_VERSION = 2;

    /** @var object|null ApiUsage or a fake with record_call() */
    private ?object $usage;
    /** @var callable fn(): float */
    private $clock;

    public function __construct(?object $usage = null, ?callable $clock = null)
    {
        $this->usage = $usage;
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    public function handle(Request $request, callable $next): Response
    {
        $start = ($this->clock)();
        $status = 500;
        try {
            $response = $next($request);
            $status = $response->status;
            return $response;
        } catch (\Throwable $e) {
            $status = $e instanceof Problem ? $e->status : 500;
            throw $e;
        } finally {
            $this->record($request, $status, (int) round((($this->clock)() - $start) * 1000));
        }
    }

    private function record(Request $request, int $status, int $ms): void
    {
        try {
            $this->usage ??= new \ApiUsage();
            $endpoint = is_array($request->route) && isset($request->route['id']) ? (string) $request->route['id'] : 'unmatched';
            $this->usage->record_call(
                self::API_VERSION,
                $request->principal !== null ? $request->principal->keyId() : 0,
                (string) ($request->header('x-ork-client') ?? ''),
                $endpoint,
                $status,
                $ms
            );
        } catch (\Throwable $e) {
            // usage accounting never fails a request
        }
    }
}
