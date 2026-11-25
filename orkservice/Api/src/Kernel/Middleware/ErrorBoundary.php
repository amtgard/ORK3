<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/** Converts a Problem or any Throwable into an application/problem+json response. Never throws. */
final class ErrorBoundary implements \Ork\Api\Kernel\Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        try {
            return $next($request);
        } catch (Problem $p) {
            return $this->render($p, $request->requestId);
        } catch (\Throwable $e) {
            try {
                error_log(sprintf(
                    '[api-v2] %s request_id=%s %s: %s in %s:%d',
                    'unhandled',
                    $request->requestId,
                    get_class($e),
                    $e->getMessage(),
                    $e->getFile(),
                    $e->getLine()
                ));
            } catch (\Throwable $ignored) {
                // logging must never break the boundary
            }
            return $this->render(
                new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error'),
                $request->requestId
            );
        }
    }

    private function render(Problem $p, string $requestId): Response
    {
        try {
            $headers = $p->headers;
            foreach (array_keys($headers) as $name) {
                if (strcasecmp((string) $name, 'Cache-Control') === 0) {
                    unset($headers[$name]);
                }
            }
            $headers['Cache-Control'] = 'no-store';
            $r = Response::json($p->toArray($requestId), $p->status, $headers);
            return $r->withHeader('Content-Type', 'application/problem+json');
        } catch (\Throwable $e) {
            $body = '{"type":"https://ork.amtgard.com/api/v2/problems/internal_error","title":"Internal Server Error",'
                . '"status":500,"code":"internal_error","request_id":"' . preg_replace('/[^0-9A-Za-z]/', '', $requestId) . '"}';
            return new Response(500, [
                'Content-Type' => 'application/problem+json',
                'Cache-Control' => 'no-store',
            ], $body);
        }
    }
}
