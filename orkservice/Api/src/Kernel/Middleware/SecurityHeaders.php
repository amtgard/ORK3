<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/**
 * Decorates every response (rendered problems included) with the fixed security
 * headers of overview 6.5. A header the response already carries is kept.
 */
final class SecurityHeaders implements Middleware
{
    public const HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer',
        'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'",
        'Strict-Transport-Security' => 'max-age=31536000',
    ];

    public function handle(Request $request, callable $next): Response
    {
        $response = $next($request);
        self::decorate($response);
        return $response;
    }

    public static function decorate(Response $response): void
    {
        $present = [];
        foreach (array_keys($response->headers) as $name) {
            $present[strtolower((string) $name)] = true;
        }
        foreach (self::HEADERS as $name => $value) {
            if (!isset($present[strtolower($name)])) {
                $response->headers[$name] = $value;
            }
        }
    }
}
